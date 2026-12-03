<?php

/**
 * Airlock export, step 2: follow the landing move until Airlock has copied and
 * verified the files: move COMPLETED and landing artifact set
 * READY_FOR_SUBMISSION. See airlock.inc.php for the flow.
 */

use OpenVRE\AirlockClient;
use OpenVRE\AirlockExportState;
use OpenVRE\LandingArtifactSetState;
use OpenVRE\LandingMoveState;


/**
 * Value of an Airlock response property, given as JSON-LD key ("airlock:state")
 * or as plain key ("state"): the move status response is not typed in the API.
 */
function airlockProperty(array $doc, string $jsonLdKey, string $plainKey): mixed
{
	return $doc[$jsonLdKey] ?? $doc[$plainKey] ?? null;
}


/**
 * States of a landing move and of its landing artifact set.
 */
function landingMoveStates(array $move): array
{
	$set = airlockProperty($move, "airlock:landingArtifactSet", "landing_artifact_set");

	return array(
		LandingMoveState::tryFrom((string) airlockProperty($move, AIRLOCK_STATE_KEY, "state")),
		is_array($set) ? LandingArtifactSetState::tryFrom((string) airlockProperty($set, AIRLOCK_STATE_KEY, "state")) : null,
	);
}


/**
 * Ids of the verified landed artifacts that can be selected for release.
 */
function releasableLandedArtifactIds(array $artifactSetRecord): array
{
	$releasable = array_filter(
		$artifactSetRecord['airlock:artifactSet']['distribution'] ?? array(),
		fn($landed) => isset($landed['@id']) && ($landed[AIRLOCK_FILE_ROLE_KEY] ?? AIRLOCK_ROLE_CANDIDATE_RELEASE) === AIRLOCK_ROLE_CANDIDATE_RELEASE
	);

	return array_values(array_map(fn($landed) => $landed['@id'], $releasable));
}


/**
 * Mark an export as landed, with the landed artifacts that can be released.
 */
function markExportReady(array $export, AirlockClient $client): void
{
	$fields = array("state" => AirlockExportState::Ready->value);
	$response = $client->getLandingArtifactSet($export['artifactSetId']);
	$ids = releasableLandedArtifactIds(airlockResponseData($response, "Export " . $export['_id'] . ": artifact set lookup failed"));
	if ($ids) {
		$fields["landingArtifactIds"] = $ids;
	}
	updateAirlockExport($export['_id'], $fields);
	// Airlock holds its own verified copy now
	cleanAirlockStaging($export);
	getAirlockLogger()->info("Landing move " . $export['moveId'] . " completed for export " . $export['_id']);
}


/**
 * Check in Airlock whether the landing move is done.
 */
function refreshExportStatus(string $exportId): array
{
	$export = getAirlockExport($exportId);
	if (is_null($export)) {
		throw new UnexpectedValueException(sprintf(AIRLOCK_MSG_EXPORT_NOT_FOUND, $exportId));
	}
	if ($export['state'] !== AirlockExportState::MoveRequested->value || empty($export['moveId'])) {
		return airlockExportSummary($export);
	}

	$client = AirlockClient::forCurrentUser();
	$move = airlockResponseData($client->getLandingMove($export['moveId']), "Export $exportId: status check of " . $export['moveId'] . " failed");
	[$moveState, $setState] = landingMoveStates($move);

	$setFailed = in_array($setState, array(LandingArtifactSetState::Failed, LandingArtifactSetState::Quarantined, LandingArtifactSetState::Expired), true);
	if ($moveState === LandingMoveState::Completed && $setState === LandingArtifactSetState::ReadyForSubmission) {
		markExportReady($export, $client);
	} elseif ($setFailed || $moveState?->isFinalFailure()) {
		$error = "Airlock could not land the files (move " . ($moveState?->value ?? "?") . ", artifact set " . ($setState?->value ?? "?") . ").";
		updateAirlockExport($exportId, array("state" => AirlockExportState::Failed->value, "error" => $error));
		cleanAirlockStaging($export);
		getAirlockLogger()->error("Export $exportId: $error");
	}
	// otherwise the move is still running

	return airlockExportSummary(getAirlockExport($exportId));
}
