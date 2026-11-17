<?php

namespace models;

class corpus_slip extends slip
{
  public function __construct($filename, $wid, $auto_id, $pos, $db, $wordform = null, $headword = null) {
    parent::__construct($auto_id ? (string)$auto_id : null, $db);
    $this->setType('corpus');
    $this->_pos = $pos;
    $this->_slipMorph = new slipmorphfeature($this->getPOS());

    if (!$auto_id) {
      $this->_filename = xmlfilehandler::validateRelativePath($filename);
      $this->_wid = xmlfilehandler::validateWordId($wid);
      $this->_wordform = $wordform ?? '';
      $this->_headword = $headword ?? '';
      try {
        $db->transaction(function () use ($db) {
          $filenameId = pathinfo(basename($this->_filename), PATHINFO_FILENAME);
          if (textidentifier::legacyChronologyParent($filenameId) !== null) {
            $id = textidentifier::forMetadata($filenameId, $db->getDatabaseHandle());
            $this->lockSourceMetadata($id);
          } elseif (preg_match('/\A[1-9][0-9]*-[1-9][0-9]*\z/', $filenameId)) {
            textidentifier::forMetadata($filenameId, $db->getDatabaseHandle());
          }

          $file = new xmlfilehandler($this->_filename);
          $word = "//dasg:w[@wid='{$this->_wid}']";
          if (count($file->getXml()->xpath($word)) !== 1) {
            throw new \RuntimeException('The word could not be identified in the corpus XML.', 404);
          }
          $source = $file->getXml()->xpath($word . '/ancestor::dasg:text[1]/@ref');
          $this->_textId = textidentifier::forMetadata((string)($source[0] ?? ''), $db->getDatabaseHandle());
          $this->lockSourceMetadata($this->_textId);
          $existingId = collection::slipExists($_SESSION['groupId'], $this->_filename, $this->_wid, $db);
          if ($existingId) {
            $this->setId((string)$existingId);
            $this->loadStoredSlip();
          } else {
            $this->createSlip();
          }
        });
      } catch (\PDOException $error) {
        throw new \RuntimeException('The corpus slip and its citation could not be saved.', 500, $error);
      }
      return;
    }
    $this->loadStoredSlip();
  }

  private function lockSourceMetadata(string $id): void {
    $rows = $this->_db->fetchAssoc('SELECT id, filepath FROM text WHERE id = ? FOR UPDATE', [$id]);
    if (!isset($rows[0]) || (string)$rows[0]['id'] !== $id) {
      throw new \RuntimeException('Create metadata for this exact source text before creating a slip.', 404);
    }
    $path = $rows[0]['filepath'] ?: $id . '.xml';
    if ($path !== $this->_filename) {
      throw new \InvalidArgumentException('The XML path does not match the source text metadata.');
    }
  }

  private function createSlip(): void {
    $this->extractWordClass($this->getPOS());
    $this->_entry = entries::getEntryByHeadwordAndWordclass($this->getHeadword(), $this->getWordClass(), $this->_db);
    $entry = $this->_db->fetchAssoc('SELECT id FROM entry WHERE id = ? AND group_id = ? FOR SHARE',
      [$this->_entry->getId(), $_SESSION['groupId']]);
    if (!$entry) {
      throw new \RuntimeException('Entry not found in this workspace.', 404);
    }
    $this->_db->exec(
      "INSERT INTO slips (filename, text_id, id, wordform, entry_id, ownedBy, reference)
       VALUES (?, ?, ?, ?, ?, ?, '')",
      [$this->_filename, $this->getTextId(), $this->getWid(), $this->getWordform(),
        $this->_entry->getId(), $_SESSION['user']]
    );
    $this->setId($this->_db->getLastInsertId());
    $this->saveSlipMorph();

    $citation = new citation($this->_db);
    $citation->attachToSlip($this->getId());
    $pagenum = $citation->getContext()['pagenum'];
    $this->_db->exec('UPDATE slips SET pagenum = ? WHERE auto_id = ?', [$pagenum, $this->getId()]);
    $this->loadStoredSlip();
    $this->addCitation($citation);
  }

  private function loadStoredSlip(): void {
    $rows = $this->_db->fetchAssoc(
      "SELECT s.* FROM slips s JOIN entry e ON e.id = s.entry_id
       WHERE s.auto_id = ? AND e.group_id = ? AND s.filename <> ''",
      [$this->getId(), $_SESSION['groupId']]
    );
    if (!isset($rows[0]) || (string)$rows[0]['auto_id'] !== (string)$this->getId()) {
      throw new \RuntimeException('Corpus slip not found in this workspace.', 404);
    }
    $slipData = $rows[0];
    $this->_filename = xmlfilehandler::validateRelativePath($slipData['filename']);
    $this->_wid = xmlfilehandler::validateWordId($slipData['id']);
    if (str_contains((string)$slipData['text_id'], '-')) {
      textidentifier::existingMetadataId($slipData['text_id'], $this->_db);
    } elseif (!$slipData['text_id']) {
      $slipData['text_id'] = corpus_browse::getTextIdFromFilepath($this->_filename, $this->_db);
    }
    $this->_entry = entries::getEntryById($slipData['entry_id'], $this->_db);
    $this->populateClass($slipData);
    $this->loadSlipMorph();
    $this->loadPiles();
  }
}
