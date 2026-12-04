<?php

namespace models;

class corpus_browse // models a corpus text or subtext
{

  private $_id; // the exact text identifier
  private $_parentText; // the parent text of this text (optional) – an instance of models\corpus_browse
  private $_title; // the title of the text (optional)
  private $_shortTitle; // the short title of the text
  private $_date, $_displayDate, $_publicationDate;
	private $_level, $_notes;
	private $_referenceTemplate;  // the template used to generate a text reference
  private $_type; //used to flag manuscripts ("ms")
  private $_filepath; // the path to the text XML (simple texts only)
  private $_writers = array();  //array of models\writer objects
	private $_writerIds = array();  //array of writer IDs for quicker performance when required
    private $_author;   //original author from corpus_text table

	private $_db;   // an instance of models\database

	public function __construct($id, $db, array $ancestors = []) {
		$this->_db = $db;
		$this->_id = $id === '0' || $id === 0 ? '0' : textidentifier::forMetadata($id, $db->getDatabaseHandle());
		if ($this->_id !== '0') {
			if (in_array($this->_id, $ancestors, true)) {
				throw new \RuntimeException('Invalid text metadata hierarchy.', 409);
			}
			$ancestors[] = $this->_id;
			$this->_load($ancestors);
		}
	}

	/**
	 * Populates the object from the DB
	 */
	private function _load(array $ancestors) {
		$sql = <<<SQL
			SELECT id, title, short_title, partOf, filepath, date, date_display, date_publication, level, notes, type, reference,
			       author
				FROM text
				WHERE id = :id
SQL;
		$results = $this->_db->fetch($sql, array(":id" => $this->getId()));
		if (!$results || (string)$results[0]['id'] !== $this->getId()) {
			throw new \RuntimeException('Text metadata not found.', 404);
		}
		$textData = $results[0];
		$this->_setTitle($textData["title"]);
        $this->_setShortTitle($textData["short_title"]);
		$this->_parentText = new self($textData['partOf'] ?: '0', $this->_db, $ancestors);
		$this->_setDate($textData['date']);
		if ($filepath = $textData["filepath"]) {
			$this->_setFilepath($filepath);
		}
		$this->_setDisplayDate($textData["date_display"]);
		if ($publicationDate = $textData["date_publication"]) {
			$this->_setPublicationDate($publicationDate);
		}
		if ($level = $textData["level"]) {
			$this->_setLevel($level);
		}
		if ($notes = $textData["notes"]) {
			$this->_setNotes($notes);
		}
		if ($type = $textData["type"]) {
			$this->_setType($type);
		}
		if ($reference = $textData["reference"]) {
			$this->_setReferenceTemplate($reference);
		}
        if ($author = $textData["author"]) {
            $this->_author = $author;
        }
		$this->_setWriters();
	}

	// SETTERS

	private function _setTitle($title) {
		$this->_title = $title;
	}

    private function _setShortTitle($title) {
        $this->_shortTitle = $title;
    }

	private function _setFilepath($filepath) {
		$this->_filepath = $filepath;
	}

	private function _setDate($date) {
		$this->_date = $date;
	}

	private function _setDisplayDate($date) {
		$this->_displayDate = $date;
	}

	private function _setPublicationDate($date) {
		$this->_publicationDate = $date;
	}

	private function _setLevel($level) {
		$this->_level = $level;
	}

	private function _setNotes($notes) {
		$this->_notes = $notes;
	}

	private function _setType($type) {
		$this->_type = $type;
	}

	private function _setReferenceTemplate($reference) {
		$this->_referenceTemplate = $reference;
	}

	/**
	 * Populates the array of models\writer objects for this text
	 */
	private function _setWriters() {
		$sql = <<<SQL
			SELECT DISTINCT tw.writer_id
				FROM text_writer tw JOIN writer w ON w.id = tw.writer_id
				WHERE tw.text_id = :id
SQL;
		$results = $this->_db->fetch($sql, array(":id" => $this->getId()));
		foreach ($results as $result) {
			$this->_writerIds[] = $result["writer_id"];
			$this->_writers[] = new writer($result["writer_id"], $this->_db);
		}
	}

	// GETTERS
	public function getId() {
		return $this->_id;
	}

	public function getTitle() {
		return $this->_title;
	}

    public function getShortTitle() {
        return $this->_shortTitle;
    }

	public function getDate() {
		return $this->_date;
	}

	public function getDisplayDate() {
		return $this->_displayDate;
	}

	public function getPublicationDate() {
		return $this->_publicationDate;
	}

	public function getLevel() {
		return $this->_level;
	}

	public function getNotes() {
		return $this->_notes;
	}

	public function getType() {
		return $this->_type;
	}

	public function getReferenceTemplate() {
		return $this->_referenceTemplate;
	}

	/**
	 * @return models\corpus_browse object
	 */
	public function getParentText() {
		return $this->_parentText;
	}

  public function getWriters() {
    return $this->_writers;
  }

  public function getAuthor() {
      return $this->_author;
  }

  public function getWriterIds() {
		return $this->_writerIds;
  }

  public function getFilepath() {
    return $this->_filepath;
  }

  public function getTransformedText(): ?string {
    $filepath = $this->getFilepath();
    if ($filepath === null || $filepath === '') {
      return null;
    }

    $file = new xmlfilehandler($filepath, xmlOptions: 0);
    $id = $this->getId();
    $isChild = str_contains($id, '-');
    if ($isChild && $file->getUri() !== '_' . $id) {
      throw new \RuntimeException('The corpus XML source does not match this child text.', 409);
    }

    $isManuscript = $this->getType() === 'ms';
    $stylesheet = $isManuscript ? 'semiDiplomatic.xsl' : 'corpus.xsl';
    $xsl = new \DOMDocument();
    $proc = new \XSLTProcessor();
    if (!$isManuscript || $isChild) {
      $proc->setSecurityPrefs($proc->getSecurityPrefs() | XSL_SECPREF_READ_FILE | XSL_SECPREF_READ_NETWORK);
    }
    if (!@$xsl->load(__DIR__ . '/../xsl/' . $stylesheet, LIBXML_NONET) || !@$proc->importStylesheet($xsl)) {
      throw new \RuntimeException('The corpus stylesheet could not be loaded.', 500);
    }
    $html = @$proc->transformToXML($file->getXml());
    if ($html === false) {
      throw new \RuntimeException('The corpus XML could not be rendered.', 500);
    }
    return $html;
  }

	/**
	 * Get child text info (on the fly to cut down on memory overhead)
	 * @return array of associative info ("id" => array("title", "level")
	 */
	public function getChildTextsInfo() {
		$childTextsInfo = array();
		$sql = <<<SQL
			SELECT id, title, date, date_display, level, partOf FROM text WHERE partOf = :id
SQL;
		$results = $this->_db->fetch($sql, array(":id" => $this->getId()));
		usort($results, static fn(array $a, array $b): int => textidentifier::compare((string)$a['id'], (string)$b['id']));
		foreach ($results as $result) {
			if ((string)$result['partOf'] !== $this->getId()) {
				continue;
			}
			$childTextsInfo[$result["id"]] = array("title" => $result["title"], "date" => $result["date"],
				"dateDisplay" => $result["date_display"], "level" => $result["level"]);
			//check for writers of child texts
			$writerSql = <<<SQL
				SELECT w.id AS id, surname_en 
					FROM writer w
					JOIN text_writer tw ON tw.writer_id = w.id AND text_id = :id 
SQL;
			$writerResults = $this->_db->fetch($writerSql, array(":id" => $result["id"]));
			if (!empty($writerResults)) {
				$writersInfo = array();
				foreach ($writerResults as $w) {
					$writersInfo[$w["id"]] = $w["surname_en"];
				}
				$childTextsInfo[$result["id"]]["writers"] = $writersInfo;
			}
		}
		return $childTextsInfo;
	}

  /**
   * Queries the DB for a list of text info
   * @return array of text and writer information
   */
  public function getTextList($parentsOnly = true) {
    $sql = <<<SQL
      SELECT * FROM text
SQL;
    if ($parentsOnly) {
        $sql .= " WHERE partOf IS NULL";
    }
    $results = $this->_db->fetch($sql);
    usort($results, static fn(array $a, array $b): int => textidentifier::compare((string)$a['id'], (string)$b['id']));
    $textsInfo = [];
    foreach ($results as $textResult) {
      $textsInfo[$textResult["id"]] = $textResult;
  /*
      $sql = <<<SQL
        SELECT * FROM writer w
          JOIN text_writer ON writer_id = w.id
          WHERE text_id = :textId
SQL;
      $writerResults = $this->_db->fetch($sql, array(":textId" => $textResult["id"]));
  */
      $textsInfo[$textResult["id"]]["writers"] = $textResult["author"];
    }
    return $textsInfo;
  }

    public function canCreateChild(): bool
    {
        return $this->getId() !== '0' && !str_contains($this->getId(), '-')
            && $this->getParentText()->getId() === '0'
            && textidentifier::supportsChildMetadata($this->_db->getDatabaseHandle());
    }

    public function save(array $data): string
    {
        $id = $this->getId();
        $insert = ($data['subTextId'] ?? '') !== '';
        $parentId = $this->getParentText()?->getId() ?? '0';
        if ($insert) {
            $submittedId = textidentifier::parse($data['subTextId']);
            if ($id !== '0') {
                if (!textidentifier::supportsChildMetadata($this->_db->getDatabaseHandle())) {
                    throw new \RuntimeException(textidentifier::NOT_MIGRATED, 409);
                }
                $parentId = $id;
                if (str_contains($parentId, '-')) {
                    throw new \InvalidArgumentException('Nested child texts are not supported.');
                }
                $submittedId = str_contains($submittedId, '-') ? $submittedId : "$parentId-$submittedId";
                textidentifier::parse($submittedId);
                self::requireMatchingParent($submittedId, $parentId);
            } else {
                if (str_contains($submittedId, '-')) {
                    textidentifier::forMetadata($submittedId, $this->_db->getDatabaseHandle());
                    throw new \InvalidArgumentException('Open the parent text to add a child.');
                }
                $data['subTextFilepath'] ??= $data['filepath'] ?? '';
            }
            $id = $submittedId;
        } elseif (array_key_exists('textId', $data) && $data['textId'] !== $id) {
            throw new \InvalidArgumentException('The text identifier cannot be changed.');
        }
        if (array_key_exists('partOf', $data)
            && $data['partOf'] !== $parentId && !($parentId === '0' && $data['partOf'] === '')) {
            throw new \InvalidArgumentException('The text parent does not match the identifier.');
        }

        $fields = self::metadataValues($data, $insert);
        $writerId = $data[$insert ? 'subTextWriterId' : 'writerId'] ?? '';
        if ($id === '0' || (!$insert && !$fields && $writerId === '')) {
            return $id;
        }
        try {
            return $this->_db->transaction(function () use ($id, $parentId, $insert, $fields, $writerId) {
                $isChild = str_contains($id, '-');
                if ($isChild) {
                    self::requireMatchingParent($id, $parentId);
                    $parent = $this->lockText($parentId);
                    if (!in_array((string)$parent['partOf'], ['', '0'], true) || str_contains($parentId, '-')) {
                        throw new \InvalidArgumentException('Nested child texts are not supported.');
                    }
                }

                if ($insert) {
                    $values = ['id' => $id, 'partOf' => $parentId === '0' ? null : $parentId] + $fields;
                    $columns = implode(', ', array_keys($values));
                    $params = implode(', ', array_fill(0, count($values), '?'));
                    try {
                        $this->_db->exec("INSERT INTO text ($columns) VALUES ($params)", array_values($values));
                    } catch (\PDOException $error) {
                        if ((int)($error->errorInfo[1] ?? 0) === 1062) {
                            throw new \RuntimeException('That text identifier already exists.', 409);
                        }
                        throw $error;
                    }
                } else {
                    $current = $this->lockText($id);
                    if ($isChild && $current['partOf'] !== $parentId) {
                        throw new \RuntimeException('The parent relationship changed. Reload the text and try again.', 409);
                    }
                    if ($fields) {
                        $assignments = implode(', ', array_map(static fn($column) => "$column = ?", array_keys($fields)));
                        $this->_db->exec("UPDATE text SET $assignments WHERE id = ?", [...array_values($fields), $id]);
                    }
                }
                $this->addWriter($id, $writerId);
                return $id;
            });
        } catch (\PDOException $error) {
            throw new \RuntimeException('The text metadata and writer changes could not be saved.', 500, $error);
        }
    }

    private static function requireMatchingParent(string $id, string $parentId): void
    {
        if (explode('-', $id, 2)[0] !== $parentId) {
            throw new \InvalidArgumentException('The text parent does not match the identifier.');
        }
    }

    private function lockText(string $id): array
    {
        $rows = $this->_db->fetchAssoc('SELECT id, partOf FROM text WHERE id = ? FOR UPDATE', [$id]);
        if (!isset($rows[0]) || (string)$rows[0]['id'] !== $id) {
            throw new \RuntimeException('Text metadata not found.', 404);
        }
        return $rows[0];
    }

    private static function metadataValues(array $data, bool $insert): array
    {
        $prefix = $insert ? 'subText' : 'text';
        $fields = [
            $prefix . 'Title' => 'title',
            $prefix . 'ShortTitle' => 'short_title',
            $prefix . 'Author' => 'author',
            $prefix . 'Date' => 'date',
            $prefix . 'DisplayDate' => 'date_display',
            $prefix . 'PublicationDate' => 'date_publication',
            $prefix . 'Level' => 'level',
            $prefix . 'Notes' => 'notes',
            $prefix . 'ReferenceTemplate' => 'reference',
            ($insert ? 'subTextFilepath' : 'filepath') => 'filepath',
        ];
        $values = [];
        foreach ($fields as $field => $column) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $value = $data[$field];
            if (!is_string($value) && !is_int($value)) {
                throw new \InvalidArgumentException('Invalid text metadata field.');
            }
            $values[$column] = (string)$value;
        }
        if (($insert || isset($values['title'])) && trim($values['title'] ?? '') === '') {
            throw new \InvalidArgumentException('A text title is required.');
        }
        if (isset($values['date'])) {
            if ($values['date'] === '') {
                $values['date'] = null;
            } elseif (!preg_match('/\A-?[0-9]{1,4}(?:\.[0-9])?\z/', $values['date'])) {
                throw new \InvalidArgumentException('Invalid internal date. Enter a year or leave it blank.');
            }
        }
        if (isset($values['level']) && !in_array($values['level'], ['0', '1', '2', '3'], true)) {
            throw new \InvalidArgumentException('Invalid text level.');
        }
        if (($values['filepath'] ?? '') !== '') {
            xmlfilehandler::validateRelativePath($values['filepath']);
        }
        return $values;
    }

    private function addWriter(string $id, mixed $writerId): void
    {
        if ($writerId === '' || $writerId === '0' || $writerId === 0) {
            return;
        }
        if ((!is_string($writerId) && !is_int($writerId)) || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$writerId)) {
            throw new \InvalidArgumentException('Invalid writer identifier.');
        }
        $writers = $this->_db->fetchAssoc('SELECT id FROM writer WHERE id = ? FOR SHARE', [$writerId]);
        if (!isset($writers[0]) || (string)$writers[0]['id'] !== (string)$writerId) {
            throw new \InvalidArgumentException('Writer not found.');
        }
        // The locked text row serializes assignments made through this workflow.
        if (!$this->_db->fetchAssoc('SELECT id FROM text_writer WHERE text_id = ? AND writer_id = ? FOR UPDATE', [$id, $writerId])) {
            $this->_db->exec('INSERT INTO text_writer (text_id, writer_id) VALUES (?, ?)', [$id, $writerId]);
        }
    }

    public static function getTextIdFromFilepath($filepath, $db, bool $lock = false) {
        $filepath = xmlfilehandler::validateRelativePath($filepath);
        $lockClause = $lock ? ' FOR UPDATE' : '';
        $filenameId = pathinfo(basename($filepath), PATHINFO_FILENAME);
        if (str_contains($filenameId, '-')) {
            try {
                $childId = textidentifier::fromCorpusRef($filenameId);
            } catch (\InvalidArgumentException) {
                $childId = null; // A custom filename, looked up by its stored path below.
            }
            if ($childId === $filenameId) {
                $childId = textidentifier::forMetadata($childId, $db->getDatabaseHandle());
                $rows = $db->fetchAssoc('SELECT id, filepath FROM text WHERE id = ?' . $lockClause, [$childId]);
                if (!isset($rows[0]) || (string)$rows[0]['id'] !== $childId) {
                    throw new \RuntimeException('Text metadata not found.', 404);
                }
                $storedPath = $rows[0]['filepath'];
                if ($storedPath === $filepath || (!$storedPath && $filepath === "$childId.xml")) {
                    return $childId;
                }
                throw new \InvalidArgumentException('The XML path does not match the child text metadata.');
            }
        }
        $rows = $db->fetchAssoc('SELECT id, filepath FROM text WHERE filepath = ?' . $lockClause, [$filepath]);
        $matches = array_values(array_filter($rows, static fn(array $row): bool => $row['filepath'] === $filepath));
        if (count($matches) > 1) {
            throw new \RuntimeException('The XML path is assigned to more than one text.', 409);
        }
        return $matches ? textidentifier::forMetadata($matches[0]['id'], $db->getDatabaseHandle()) : null;
    }
}
