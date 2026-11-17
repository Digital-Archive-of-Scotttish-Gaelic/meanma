<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;

final class CorpusMetadataFixture
{
    public static function install(PDO $db): void
    {
        $db->exec(<<<SQL
            CREATE TABLE text (
                id INT UNSIGNED NOT NULL PRIMARY KEY, partOf VARCHAR(255), date DECIMAL(5,1),
                title TEXT NOT NULL, short_title VARCHAR(255), date_display VARCHAR(20), filepath VARCHAR(255),
                date_publication VARCHAR(255), level TINYINT NOT NULL DEFAULT 0, notes TEXT, type VARCHAR(10),
                reference TEXT, author VARCHAR(100), reference_volume VARCHAR(255), publisher VARCHAR(255)
            );
            CREATE TABLE writer (
                id INT NOT NULL PRIMARY KEY, surname_gd VARCHAR(100), forenames_gd VARCHAR(100),
                surname_en VARCHAR(100), forenames_en VARCHAR(100), title VARCHAR(100), nickname VARCHAR(100),
                yob INT, yod INT, district_1_id INT, district_2_id INT, preferred_name VARCHAR(100), notes TEXT,
                lastUpdated TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE text_writer (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, text_id VARCHAR(255) NOT NULL, writer_id INT NOT NULL);
            CREATE TABLE entry (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, group_id INT NOT NULL, headword VARCHAR(255) NOT NULL,
                wordclass VARCHAR(100) NOT NULL, subclass VARCHAR(255), etymology TEXT, notes TEXT,
                updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE slips (
                auto_id INT AUTO_INCREMENT PRIMARY KEY, text_id VARCHAR(255) NOT NULL, reference TEXT NOT NULL,
                pagenum SMALLINT, filename VARCHAR(255) NOT NULL, id VARCHAR(255) NOT NULL, starred TINYINT DEFAULT 0,
                wordform VARCHAR(255), notes TEXT, entry_id INT NOT NULL, locked TINYINT DEFAULT 0,
                slipStatus TINYINT DEFAULT 1, subsense_id INT, ownedBy VARCHAR(255) NOT NULL, updatedBy VARCHAR(255),
                lastUpdated TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE slipMorph (slip_id INT NOT NULL, relation VARCHAR(100) NOT NULL, value VARCHAR(100) NOT NULL);
            CREATE TABLE citation (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, type VARCHAR(30) NOT NULL DEFAULT 'draft',
                preContextScope SMALLINT, postContextScope SMALLINT, preContextString TEXT, postContextString TEXT,
                lastUpdated TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE slip_citation (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, slip_id INT NOT NULL, citation_id INT NOT NULL, KEY (slip_id), KEY (citation_id)
            );
            CREATE TABLE translation (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                content TEXT NOT NULL,
                type ENUM('working', 'final') NOT NULL DEFAULT 'working',
                lastUpdated TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            );
            CREATE TABLE citation_translation (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                citation_id INT UNSIGNED NOT NULL,
                translation_id INT UNSIGNED NOT NULL
            );
            CREATE TABLE emendation (
                id INT AUTO_INCREMENT PRIMARY KEY, citation_id INT NOT NULL, token_id VARCHAR(255) NOT NULL,
                type VARCHAR(30), position VARCHAR(30), content TEXT, lastUpdated TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE deletion (
                id INT AUTO_INCREMENT PRIMARY KEY, citation_id INT NOT NULL, token_id_start VARCHAR(255) NOT NULL,
                token_id_end VARCHAR(255) NOT NULL, lastUpdated TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE sense (id INT PRIMARY KEY, entry_id INT NOT NULL, name VARCHAR(255), description TEXT);
            CREATE TABLE slip_sense (slip_id INT NOT NULL, sense_id INT NOT NULL);
            CREATE TABLE subsense (id INT PRIMARY KEY, entry_id INT NOT NULL, subsense_of INT, sortOrder INT);
            INSERT INTO text (id,partOf,date,title,short_title,filepath) VALUES
                (268,NULL,1800.5,'Fixture parent','Fixture parent','268.xml'),
                (804,NULL,1500.0,'Manuscripts','Manuscripts',NULL),
                (80401,'804',1700.5,'Legacy child','Legacy child',NULL),
                (80402,'804',NULL,'Undated legacy child','Undated legacy child',NULL);
            INSERT INTO writer (id, surname_en, forenames_en) VALUES (1, 'Parentwriter', 'Pat'), (2, 'Childwriter', 'Chris');
            INSERT INTO text_writer (text_id, writer_id) VALUES ('268', 1), ('80401', 1);
            INSERT INTO entry (id, group_id, headword, wordclass) VALUES (1, 1, 'paper fixture', 'noun'), (2, 2, 'private paper fixture', 'noun');
            INSERT INTO slips (auto_id, text_id, reference, filename, id, wordform, entry_id, ownedBy) VALUES
                (1, '80401', '', '', '', 'legacy', 1, 'active@example.test'),
                (2, '268', '', '', '', 'private', 2, 'other@example.test'),
                (3, '268', '', '', '', 'assignable', 1, 'active@example.test');
        SQL);
    }

    public static function seedCitationSecurity(PDO $db): void
    {
        $db->exec(<<<SQL
            INSERT INTO text (id, partOf, title, filepath) VALUES
                ('269', NULL, 'Citation container', 'citation-nested.xml'),
                ('269-2', '269', 'Citation text', 'citation-nested.xml');
            INSERT INTO entry (id, group_id, headword, wordclass) VALUES
                (40, 1, 'citation paper', 'noun'), (41, 1, 'citation lock', 'noun'),
                (42, 2, 'citation foreign', 'noun'), (43, 1, 'citation corpus', 'noun');
            INSERT INTO slips (auto_id, text_id, reference, filename, id, wordform, entry_id, locked, ownedBy) VALUES
                (40, '268', '', '', '', 'paper', 40, 0, 'active@example.test'),
                (41, '268', '', '', '', 'locked', 41, 1, 'active@example.test'),
                (42, '268', '', '', '', 'outside', 42, 0, 'active@example.test'),
                (43, '269-2', '', 'citation-nested.xml', 'main', 'central', 43, 0, 'active@example.test'),
                (44, '269-2', '', 'citation-nested.xml', 'main', 'central', 43, 1, 'other@example.test'),
                (45, '269-2', '', 'citation-nested.xml', 'main', 'central', 42, 0, 'active@example.test');
            INSERT INTO citation (id, type, preContextScope, postContextScope, preContextString, postContextString) VALUES
                (40, 'draft', 0, 0, '<em onclick="fixture()">safe</em><script>fixture()</script>', '<br><strong>format</strong>'),
                (41, 'draft', 0, 0, '', ''), (42, 'draft', 0, 0, '', ''),
                (43, 'draft', 2, 1, '', ''), (44, 'draft', 2, 1, '', ''), (45, 'draft', 2, 1, '', '');
            INSERT INTO slip_citation (slip_id, citation_id) VALUES (40,40),(41,41),(42,42),(43,43),(44,44),(45,45);
            INSERT INTO translation (id, type, content) VALUES
                (40,'working','<strong onclick="fixture()">kept</strong><a href="javascript:fixture()">link</a>'),
                (41,'working','locked'),(42,'working','outside');
            INSERT INTO citation_translation (citation_id, translation_id) VALUES (40,40),(41,41),(42,42);
            INSERT INTO emendation (id, citation_id, token_id, type, position, content) VALUES
                (43,43,'pre_1','other','before','" onmouseover="fixture()'),
                (44,44,'pre_1','other','before','locked'),(45,45,'pre_1','other','before','outside');
            INSERT INTO deletion (id, citation_id, token_id_start, token_id_end) VALUES
                (43,43,'post_1','post_1'),(44,44,'post_1','post_1'),(45,45,'post_1','post_1');
        SQL);
    }

    public const CITATION_XML = <<<'XML'
        <text xmlns="https://dasg.ac.uk/corpus/" ref="_269">
          <p><text ref="_269-1"><w wid="sibling">sibling</w></text>
          <text ref="_269-2"><w wid="before">before</w><w wid="main">central</w><w wid="after">after</w></text></p>
        </text>
        XML;

    public static function migrate(PDO $db): void
    {
        $db->exec(<<<SQL
            ALTER TABLE text
                MODIFY id VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NOT NULL,
                MODIFY partOf VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin NULL,
                ALGORITHM=COPY
        SQL);
    }

    public const CHILD_XML = <<<'XML'
        <text xmlns="https://dasg.ac.uk/corpus/" ref="_268-2">
            <pb n="17"/>
            <p><w wid="_268_d1" join="none">before</w>
                <w wid="_268_d2" join="none">childword</w>
                <w wid="_268_d3" join="none">after</w></p>
        </text>
        XML;
}
