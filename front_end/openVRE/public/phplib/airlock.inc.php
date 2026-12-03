<?php

/**
 * Export of workspace files through the TRE Airlock.
 *
 * Flow:
 *  1. requestLandingMove(): the files are staged in the NFS shared with
 *     Airlock and a landing move is created. Airlock copies and verifies the
 *     bytes asynchronously, producing an immutable landing artifact set.
 *  2. refreshExportStatus(): polls the landing artifact set until it is
 *     READY_FOR_SUBMISSION (or failed).
 *  3. createAirlockSubmission(): optional, creates the egress submission over
 *     the landed artifacts. It can also be done from the Airlock UI.
 *
 * Export requests are tracked in the 'airlockExports' collection.
 *
 * Files: airlock.inc.php (shared helpers), airlockLandingMove.inc.php and
 * airlockLandingRequest.inc.php (1), airlockExportStatus.inc.php (2) and
 * airlockSubmission.inc.php (3).
 *
 * Identifiers are logical TRE URIs (tre://...). The staged copy of each file
 * is implied by convention: AIRLOCK_STAGING_DIR/<project>/<stagingId>/<path>,
 * where <path> is the file path inside the project and <stagingId> is the
 * landing move clientRequestId.
 */

use OpenVRE\AirlockException;
use OpenVRE\AirlockTokenProvider;
use OpenVRE\LoggerFactory;
use OpenVRE\User;


const AIRLOCK_PREFIX                  = "airlock:";
const AIRLOCK_STATE_KEY               = "airlock:state";
const AIRLOCK_FILE_ROLE_KEY           = "airlock:fileRole";
const AIRLOCK_ROLE_CANDIDATE_RELEASE  = "candidate_release";
const AIRLOCK_ROLE_SUPPORTING         = "supporting";

const AIRLOCK_MSG_NOT_ALLOWED         = "User not allowed to export files.";
const AIRLOCK_MSG_EXPORT_NOT_FOUND    = "Export request %s not found.";
const AIRLOCK_MSG_ONLY_EXECUTIONS     = "Only files produced by a tool execution can be exported.";

// JSON-LD namespaces of the Airlock contract v1. They are identifiers that
// must match the contract exactly, not URLs that are fetched.
const AIRLOCK_NS_SCHEMA    = "http://schema.org/"; // NOSONAR
const AIRLOCK_NS_CROISSANT = "http://mlcommons.org/croissant/"; // NOSONAR
const AIRLOCK_NS_PROV      = "http://www.w3.org/ns/prov#"; // NOSONAR
const AIRLOCK_NS_DCT       = "http://purl.org/dc/terms/"; // NOSONAR

const AIRLOCK_JSONLD_CONTEXT = array(
	"@vocab"  => AIRLOCK_NS_SCHEMA,
	"sc"      => AIRLOCK_NS_SCHEMA,
	"cr"      => AIRLOCK_NS_CROISSANT,
	"prov"    => AIRLOCK_NS_PROV,
	"dct"     => AIRLOCK_NS_DCT,
	"airlock" => "https://example.org/airlock#",
	"tre"     => "https://example.org/tre#",
);
const AIRLOCK_VOCABULARY = array(AIRLOCK_NS_SCHEMA, AIRLOCK_NS_CROISSANT, AIRLOCK_NS_PROV);
const AIRLOCK_JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;


function getAirlockLogger()
{
	static $logger = null;

	if ($logger === null) {
		$logger = LoggerFactory::getLogger('Airlock interface');
	}

	return $logger;
}


/**
 * Logical TRE URI for an entity, e.g. tre://user/<id>. Airlock resolves these
 * to physical locations, so the contract does not depend on the storage.
 */
function airlockTreUri(string ...$parts): string
{
	$prefix = (string) $GLOBALS['airlockTreUriPrefix'];
	$prefix = str_ends_with($prefix, "://") ? $prefix : rtrim($prefix, "/") . "/";

	return $prefix . implode("/", array_map('rawurlencode', $parts));
}


/**
 * Requester of an Airlock request: tre://user/<issuer|subject>, the principal
 * Airlock derives from the bearer token, or the Keycloak subject as fallback.
 */
function airlockRequester(User $user): array
{
	$principal = AirlockTokenProvider::principalId() ?? $user->getSecretsId();

	return array("@type" => "sc:Person", "@id" => airlockTreUri("user", $principal));
}


/**
 * Common head of an Airlock create request: JSON-LD context, type and the
 * contract profiles it conforms to (comma separated in the given setting).
 */
function airlockRequestHead(string $type, string $profilesSetting): array
{
	$profiles = array_values(array_filter(array_map('trim', explode(",", (string) ($GLOBALS[$profilesSetting] ?? "")))));
	if (!$profiles) {
		throw new UnexpectedValueException("Airlock contract profiles are not configured ($profilesSetting).");
	}

	return array(
		"@context"               => AIRLOCK_JSONLD_CONTEXT,
		"@type"                  => $type,
		"dct:conformsTo"         => $profiles,
		"airlock:usesVocabulary" => AIRLOCK_VOCABULARY,
	);
}


/**
 * RFC 8785 (JCS) canonical JSON. Covers the subset of JSON produced here:
 * strings, integers, booleans, null, lists and objects with ASCII keys.
 */
function jcsCanonicalize(mixed $value): string
{
	if (is_array($value)) {
		if ($value !== array() && !array_is_list($value)) {
			ksort($value, SORT_STRING);
			$members = array();
			foreach ($value as $k => $v) {
				$members[] = json_encode((string) $k, AIRLOCK_JSON_FLAGS) . ":" . jcsCanonicalize($v);
			}
			return "{" . implode(",", $members) . "}";
		}
		return "[" . implode(",", array_map('jcsCanonicalize', $value)) . "]";
	}
	if (is_float($value)) {
		throw new InvalidArgumentException("Floating point numbers are not supported in Airlock manifests.");
	}

	return json_encode($value, AIRLOCK_JSON_FLAGS);
}


function getAirlockExport(string $exportId): ?array
{
	return $GLOBALS['airlockExportsCol']->findOne(array('_id' => $exportId, 'owner' => $_SESSION['internalUserId']));
}


function updateAirlockExport(string $exportId, array $fields): void
{
	$fields['updatedAt'] = date(DATE_ATOM);
	$GLOBALS['airlockExportsCol']->updateOne(array('_id' => $exportId), array('$set' => $fields));
}


/**
 * Public view of an export record, as returned to the browser.
 */
function airlockExportSummary(array $export): array
{
	return array(
		"id"           => $export['_id'],
		"state"        => $export['state'],
		"files"        => $export['fileNames'] ?? array(),
		"submissionId" => $export['submissionId'] ?? null,
		"airlockUrl"   => $GLOBALS['airlockUrl'],
		"error"        => $export['error'] ?? null,
	);
}


/**
 * Data of an Airlock response, or AirlockException if the request failed.
 */
function airlockResponseData(array $response, string $context): array
{
	if (!$response['ok']) {
		getAirlockLogger()->error("$context: " . $response['error']);
		throw AirlockException::fromResponse($response);
	}

	return $response['data'];
}
