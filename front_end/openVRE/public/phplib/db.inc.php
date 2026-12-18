<?php

use OpenVRE\User;

$connectionUri = "mongodb://" . getenv('MONGO_CREDENTIALS') . "@" . getenv('MONGO_SERVER') . "/?authSource=" . getenv('MONGO_MAIN_DB');
$clientTypeMap = array('typeMap' => array('root' => 'array', 'document' => 'array', 'array' => 'array'));
$VREConn =  new MongoDB\Client($connectionUri, array('readConcernLevel' => 'local'), $clientTypeMap);


$dbname = getenv('MONGO_MAIN_DB');
$GLOBALS['mongodbClient']         = $VREConn;
$databaseConnection = $VREConn->getDatabase($dbname);
$userTypeMap = ['typeMap' => ['array' => 'array', 'root' => User::class, 'document' => 'array']];

$GLOBALS['usersCol']        = $databaseConnection->getCollection('users', $userTypeMap);
$GLOBALS['filesCol']        = $databaseConnection->files;
$GLOBALS['filesMetaCol']    = $databaseConnection->filesMetadata;
$GLOBALS['logMailCol']      = $databaseConnection->checkMail;
$GLOBALS['toolsCol']        = $databaseConnection->getCollection('tools');
$GLOBALS['fileFormatsCol']  = $databaseConnection->file_formats;
$GLOBALS['dataTypesCol']    = $databaseConnection->data_types;
$GLOBALS['helpsCol']        = $databaseConnection->helps;
$GLOBALS['sampleDataCol']   = $databaseConnection->sampleData;
$GLOBALS['actionLogs']      = $databaseConnection->action_logs;
$GLOBALS['rolePermissions']      = $databaseConnection->role_permissions;
$GLOBALS['sitesCol']   = $databaseConnection->sites;

// Guacamole MariaDB connection
$guacamoleDsn =
    "mysql:host=" . getenv('GUACAMOLE_DB_HOST') .
    ";port=" . getenv('GUACAMOLE_DB_PORT') .
    ";dbname=" . getenv('GUACAMOLE_DB') .
    ";charset=utf8mb4";

$guacamoleConn = new PDO(
    $guacamoleDsn,
    getenv('GUACAMOLE_DB_USER'),
    getenv('GUACAMOLE_DB_PASSWORD'),
    array(
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    )
);

$GLOBALS['guacamoleConn'] = $guacamoleConn;
