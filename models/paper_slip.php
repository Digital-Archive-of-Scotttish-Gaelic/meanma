<?php

namespace models;

class paper_slip extends slip
{
	/**
	 * @param $entryId  : a paper slip always requires an entryId, regardless of whether is new or exisitng
	 * @param int $id  : an optional ID. If given, the paper slip will be loaded from the DB otherwise it will be
	 *  created
	 */
	public function __construct($id, $entryId, $wordform, $db) {
		parent::__construct($id, $db);
		$this->setType("paper");
		$stored = null;
		if ($id) {
			$rows = $db->fetchAssoc(
				"SELECT s.* FROM slips s JOIN entry e ON e.id = s.entry_id
				 WHERE s.auto_id = ? AND e.group_id = ? AND s.filename = ''",
				[$id, $_SESSION['groupId']]
			);
			if (!isset($rows[0]) || (string)$rows[0]['auto_id'] !== (string)$id) {
				throw new \RuntimeException('Paper slip not found in this workspace.', 404);
			}
			$stored = $rows[0];
			$entryId = $stored['entry_id'];
		}
		$this->_entryId = $entryId;
		if ($wordform) {
			$this->setWordform($wordform);
		}
		$this->_entry = entries::getEntryById($entryId, $this->_db);
		if (!$this->_entry || (string)$this->_entry->getGroupId() !== (string)$_SESSION['groupId']) {
			throw new \RuntimeException('Entry not found in this workspace.', 404);
		}
		$this->_wordClass = $this->_entry->getWordclass();
		$this->setPOS($this->_wordClasses[$this->_wordClass][0]);   //set the first element of the wordClasses array
																																//for this wordClass as the default POS
		$this->__load($stored);
	}

	private function __load(?array $stored) {
		$this->_slipMorph = new slipmorphfeature($this->getPOS());
		if ($stored === null) {
			try {
				$stored = $this->_db->transaction(function () {
                    $entry = $this->_db->fetchAssoc('SELECT id FROM entry WHERE id = ? AND group_id = ? FOR SHARE',
                        [$this->_entry->getId(), $_SESSION['groupId']]);
                    if (!$entry) {
                        throw new \RuntimeException('Entry not found in this workspace.', 404);
                    }
					$this->_headword = $this->_entry->getHeadword();
					$this->_db->exec(
						"INSERT INTO slips (filename, text_id, id, entry_id, wordform, ownedBy, reference)
						 VALUES ('', '', '', ?, ?, ?, '')",
						[$this->_entry->getId(), $this->getWordform(), $_SESSION['user']]
					);
					$this->setId($this->_db->getLastInsertId());
					$this->saveSlipMorph();
					return $this->_db->fetchAssoc('SELECT * FROM slips WHERE auto_id = ?', [$this->getId()])[0];
				});
			} catch (\PDOException $error) {
				throw new \RuntimeException('The paper slip could not be saved.', 500, $error);
			}
		}
		$this->populateClass($stored);
		$this->loadSlipMorph();  //load the slipMorph data from the DB
		$this->loadPiles(); //load the sense objects
		return $this;
	}

}
