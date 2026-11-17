<?php

declare(strict_types=1);

use Tests\Support\CorpusMetadataFixture;
use Tests\Support\TestEnvironment;

require_once __DIR__ . '/../Support/TestEnvironment.php';
require_once __DIR__ . '/../Support/CorpusMetadataFixture.php';

TestEnvironment::assertDatabaseOptIn();
$credentials = TestEnvironment::databaseCredentials();

$action = $argv[1] ?? '';
$databaseName = $argv[2] ?? '';
try {
    TestEnvironment::assertGeneratedDatabaseName($databaseName);
} catch (RuntimeException $exception) {
    fwrite(STDERR, "Invalid test database name\n");
    exit(2);
}

$admin = new PDO(
    'mysql:host=' . $credentials['host'] . ';charset=utf8mb4',
    $credentials['user'],
    $credentials['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

if ($action === 'drop') {
    $admin->exec("DROP DATABASE IF EXISTS `{$databaseName}`");
    exit;
}

if (in_array($action, ['last-used', 'issue-count', 'set-recovery', 'corpus-state', 'migrate-corpus', 'child-xml', 'lock-slips', 'slip-security-state', 'citation-seed', 'citation-xml', 'citation-state', 'citation-delete-failure', 'citation-clear-failure', 'citation-revoke-member'], true)) {
    $database = new PDO(
        'mysql:host=' . $credentials['host'] . ';dbname=' . $databaseName . ';charset=utf8mb4',
        $credentials['user'],
        $credentials['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    if ($action === 'citation-seed') {
        CorpusMetadataFixture::seedCitationSecurity($database);
    } elseif ($action === 'citation-xml') {
        echo CorpusMetadataFixture::CITATION_XML;
    } elseif ($action === 'citation-delete-failure') {
        $database->exec("CREATE TRIGGER reject_citation_delete BEFORE DELETE ON citation
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'isolated citation SQL failure'");
    } elseif ($action === 'citation-clear-failure') {
        $database->exec('DROP TRIGGER reject_citation_delete');
    } elseif ($action === 'citation-revoke-member') {
        $database->exec("DELETE FROM userGroupMembers WHERE groupId=1 AND userEmail='collaborator@example.test'");
    } elseif ($action === 'citation-state') {
        $state = [];
        foreach (['entry', 'slips', 'citation', 'slip_citation', 'translation', 'citation_translation', 'emendation', 'deletion'] as $table) {
            $state[$table] = $database->query("SELECT * FROM $table ORDER BY 1,2")->fetchAll(PDO::FETCH_ASSOC);
        }
        echo json_encode($state, JSON_THROW_ON_ERROR);
    } elseif ($action === 'migrate-corpus') {
        CorpusMetadataFixture::migrate($database);
    } elseif ($action === 'child-xml') {
        echo CorpusMetadataFixture::CHILD_XML;
    } elseif ($action === 'lock-slips') {
        $id = $argv[3] ?? '';
        if (!ctype_digit($id)) {
            throw new RuntimeException('Invalid fixture slip ID.');
        }
        $statement = $database->prepare('UPDATE slips SET locked = 1, subsense_id = 7 WHERE auto_id IN (3, ?)');
        $statement->execute([$id]);
    } elseif ($action === 'slip-security-state') {
        echo json_encode($database->query('SELECT auto_id, locked, subsense_id, notes FROM slips ORDER BY auto_id')
            ->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR), PHP_EOL;
    } elseif ($action === 'last-used') {
        echo $database->query(
            "SELECT UNIX_TIMESTAMP(lastUsed) FROM userGroupMembers WHERE userEmail='active@example.test' AND groupId=1"
        )->fetchColumn(), PHP_EOL;
    } elseif ($action === 'issue-count') {
        echo $database->query('SELECT COUNT(*) FROM issue')->fetchColumn(), PHP_EOL;
    } elseif ($action === 'corpus-state') {
        echo json_encode($database->query('SELECT id,title,date FROM text ORDER BY id')->fetchAll(PDO::FETCH_NUM)), PHP_EOL;
    } else {
        $token = 'isolated-http-recovery-token';
        $created = time();
        $authorization = 'v2:' . $created . ':' . ($created + 1800) . ':' . hash('sha256', $token);
        $statement = $database->prepare(
            "UPDATE user SET passwordAuth = :authorization WHERE email = 'active@example.test'"
        );
        $statement->execute(['authorization' => $authorization]);
        echo $token, PHP_EOL;
    }
    exit;
}

if ($action !== 'create') {
    fwrite(STDERR, "Expected a supported fixture action\n");
    exit(2);
}

$admin->exec("CREATE DATABASE `{$databaseName}` CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci");
$database = new PDO(
    'mysql:host=' . $credentials['host'] . ';dbname=' . $databaseName . ';charset=utf8mb4',
    $credentials['user'],
    $credentials['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$database->exec(<<<SQL
    CREATE TABLE user (
        email varchar(255) NOT NULL PRIMARY KEY,
        password varchar(255) NOT NULL,
        salt varchar(50) NOT NULL,
        firstname varchar(255) NOT NULL,
        lastname varchar(255) NOT NULL,
        slip_admin tinyint(1) NOT NULL DEFAULT 1,
        passwordAuth varchar(255) NULL,
        isActive tinyint NOT NULL DEFAULT 1,
        superuser tinyint(1) NOT NULL DEFAULT 0,
        must_change_password tinyint(1) NOT NULL DEFAULT 0,
        auth_version bigint unsigned NOT NULL DEFAULT 1,
        last_logged_in timestamp NULL,
        updated timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    );
    CREATE TABLE userGroup (
        id int NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name varchar(255) NOT NULL,
        theme varchar(255) NULL
    );
    CREATE TABLE userGroupMembers (
        userId int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        groupId int NOT NULL,
        userEmail varchar(255) NOT NULL,
        lastUsed timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    );
    CREATE TABLE issue (
        id int NOT NULL AUTO_INCREMENT PRIMARY KEY,
        description text NOT NULL,
        userEmail varchar(255) NOT NULL,
        status varchar(50) NOT NULL,
        updated timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    );
    CREATE TABLE security_audit (
        id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
        actor_email varchar(255) NOT NULL,
        target_email varchar(255) NULL,
        action varchar(64) NOT NULL,
        outcome varchar(32) NOT NULL,
        details_json text NULL,
        created_at timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP
    );
SQL);

$insert = $database->prepare(
    'INSERT INTO user(email,password,salt,firstname,lastname,slip_admin,isActive,superuser)
     VALUES(?,?,?,?,?,?,?,?)'
);
foreach ([
    ['active@example.test', true, 0],
    ['inactive@example.test', false, 0],
    ['collaborator@example.test', true, 0],
    ['admin@example.test', true, 1],
    ['editor@example.test', true, 2],
] as [$email, $active, $role]) {
    $salt = 'http-test-salt-' . (int) $active;
    $insert->execute([$email, md5($salt . 'test-password'), $salt, 'HTTP', 'Tester', 1, (int) $active, $role]);
}
$database->exec("INSERT INTO userGroup(name,theme) VALUES ('Test group','123456')");
$database->exec("INSERT INTO userGroupMembers(groupId,userEmail,lastUsed) VALUES (1,'active@example.test','2000-01-01 00:00:00')");
$database->exec("INSERT INTO userGroupMembers(groupId,userEmail,lastUsed) VALUES (1,'admin@example.test','2000-01-01 00:00:00'),(1,'editor@example.test','2000-01-01 00:00:00'),(1,'collaborator@example.test','2000-01-01 00:00:00')");

if (($argv[3] ?? '') === 'corpus') {
    CorpusMetadataFixture::install($database);
}
