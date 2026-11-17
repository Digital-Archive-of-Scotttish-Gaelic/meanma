<?php

namespace models;

use InvalidArgumentException;
use RuntimeException;

require_once __DIR__ . '/includes/applicationBootstrap.php';
require_once 'includes/securityBootstrap.php';

$action = $_POST['action'] ?? $_GET['action'] ?? '';
if (!is_string($action)) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Invalid action.']);
    exit;
}
if (security::isAjaxMutation($action)) {
	security::requireStateChangingRequest();
}

try {
$db = new database(throwErrors: true);
$citationInput = $_POST + $_GET;

// A request-supplied workspace may only name one of the authenticated user's
// existing groups. Most actions continue to use the session's current group.
if (isset($_REQUEST['groupId'])) {
	$authenticatedUser = users::getUser($_SESSION['user']);
	$allowedGroupIds = array_map(
		fn($group) => (string) $group->getId(),
		$authenticatedUser->getGroups()
	);
	if (!is_string($_REQUEST['groupId']) || !in_array($_REQUEST['groupId'], $allowedGroupIds, true)) {
		http_response_code(403);
		header('Content-Type: application/json; charset=utf-8');
		echo json_encode(['error' => 'forbidden']);
		exit;
	}
}

switch ($action) {
	case "msPopulateModal":
		$ms = manuscripts::getMSById($_GET["id"] ?? null);
		$data = $ms->getModalData($_GET["chunkId"]);
		echo json_encode($data);
		break;
	case "msGetEditionHtml":
		$ms = manuscripts::getMSById($_GET["id"] ?? null);
		$xml = $ms->getXml();
		$xsl = new \DOMDocument;
		$filename = $_GET["mode"] == "diplo" ? "diplomatic.xsl" : "semiDiplomatic.xsl";
		$xsl->load('xsl/' . $filename);
		$proc = new \XSLTProcessor;
		$proc->importStyleSheet($xsl);
		echo $proc->transformToXML($xml);
		break;
	case "getUsername":
			http_response_code(404);
			echo json_encode(array("error" => "not_found"));
		break;
    case "getContext":
        new workspacewrite($db, lockMembership: false);
        $slipId = workspacewrite::id($citationInput['slipId'] ?? null, 2147483647);
        $source = collection::getSlipBySlipId($slipId, $db);
        $rawId = $citationInput['citationId'] ?? '-1';
        $id = $rawId === '-1' ? null : workspacewrite::id($rawId);
        if ($id !== null && !citation::isAttachedToSlip($slipId, $id, $db)) {
            throw new RuntimeException('Citation not found on this slip.', 404);
        }
        $citation = new citation($db, $id, $source);
        $citation->setType(citationmutation::choice($citationInput['type'] ?? null, citation::$types));
        $citation->setPreContextScope(citationmutation::scope($citationInput['preScope'] ?? null));
        $citation->setPostContextScope(citationmutation::scope($citationInput['postScope'] ?? null));
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($citation->getContext(true), JSON_INVALID_UTF8_SUBSTITUTE);
        break;
	case "getSlips":
		$slipInfo = collection::getAllSlipInfo($_GET["offset"], $_GET["limit"], $_GET["search"], $_GET["sort"], $_GET["order"], $_GET["type"], $db);
		echo json_encode($slipInfo);
		break;
	case "updatePrintList":
			if ($_GET["addSlip"]) {
				$_SESSION["printSlips"][$_GET["addSlip"]] = $_GET["addSlip"];
			} else if ($_GET["removeSlip"]) {
				unset($_SESSION["printSlips"][$_GET["removeSlip"]]);
			}
			//return the size of the array
			echo json_encode(array("count" => count($_SESSION["printSlips"])));
		break;
  case "loadSlip":
    $slipId = $_POST['auto_id'] ?? $_GET['auto_id'] ?? null;
    if (!$slipId) {
        throw new InvalidArgumentException('A slip identifier is required.');
    }
    $slip = collection::getSlipBySlipId($slipId, $db);
    $index = $_POST['index'] ?? $_GET['index'] ?? null;
    if (is_string($index) && ctype_digit($index)) {
        $slip->updateResults($index);
    }
    $textId = $slip->getTextId();
    $referenceTemplate = $slip->getReferenceFromTemplate();
    $results = array("locked"=>$slip->getLocked(), "auto_id"=>$slip->getId(), "owner"=>$slip->getOwnedBy(),
	    "starred"=>$slip->getStarred(), "notes"=>$slip->getNotes(), "type"=>$slip->getType(),
      "wordClass"=>$slip->getWordClass(), "senses"=>$slip->getPilesInfo(),
      "lastUpdated"=>$slip->getLastUpdated(), "textId"=>$textId, "slipMorph"=>$slip->getSlipMorph()->getProps(),
	    "referenceTemplate"=>$referenceTemplate);
    //code required for modal slips
    $citations = $slip->getCitations();
    foreach ($citations as $citation) {
    	$citationId = $citation->getId();
	    $context = $citation->getContext(false);
	    $results["citation"][$citationId]["type"] = $citation->getType();
	    $results["citation"][$citationId]["context"] = $context["html"];
	    foreach ($citation->getTranslations() as $translation) {
	    	$tid = $translation->getId();
		    $results["citation"][$citationId]["translation"][$tid]["content"] = $translation->getContentHtml();
		    $results["citation"][$citationId]["translation"][$tid]["type"] = $translation->getType();
	    }
    }
    $results['isOwner'] = $slip->getOwnedBy() == $_SESSION["user"];
    $user = users::getUser($_SESSION["user"]);
    $superuser = $user->getSuperuser();
    $results["canEdit"] =  $superuser || (!$slip->getIsLocked()) ? 1 : 0;
    //
    header('Content-Type: application/json');
    echo json_encode($results);
    break;
	case "getCitationsBySlipId":
		$citationInfo = array();
		$citationIds = collection::getCitationIdsForSlip($_GET["slipId"], $db);
		foreach ($citationIds as $cid) {
			$citation = new citation($db, $cid);
			$translations = $citation->getTranslations();
			$translation = isset($translations[0]) ? $translations[0]->getContentHtml() : null;
			$slip = $citation->getSlip();
			$reference = $slip->getReference();   //deprecate once auto references are in place
	//		$page = $slip->getPage();   //also a temporary solution SB - remember that this WILL slow the system
			$referenceFromTemplate = $slip->getReferenceFromTemplate(); //refactor once manual references are deprecated
			$citationInfo[$citation->getType()] = array("cid"=>$cid, "context"=>$citation->getContext(false), "translation"=>$translation, "reference"=>$reference,
				"referenceFromTemplate"=>$referenceFromTemplate);
		}
		echo json_encode($citationInfo);
    break;
    case "loadCitation":
        new workspacewrite($db, lockMembership: false);
        $rawId = $citationInput['id'] ?? null;
        $id = $rawId === '-1' ? null : workspacewrite::id($rawId);
        $source = null;
        if ($id === null || isset($citationInput['slipId'])) {
            $slipId = workspacewrite::id($citationInput['slipId'] ?? null, 2147483647);
            $source = collection::getSlipBySlipId($slipId, $db);
            if ($id !== null && !citation::isAttachedToSlip($slipId, $id, $db)) {
                throw new RuntimeException('Citation not found on this slip.', 404);
            }
        }
        $citation = new citation($db, $id, $source);
        $edit = (int)citationmutation::choice($citationInput['edit'] ?? '0', ['0', '1', '2']);
        $tagContext = ($citationInput['context'] ?? 'true') !== 'false';
        $context = $citation->getContext($tagContext, $edit);
        $translations = $citation->getTranslations();
        $response = [
            'id' => $citation->getId() ?? -1,
            'preScope' => $citation->getPreContextScope(),
            'postScope' => $citation->getPostContextScope(),
            'type' => $citation->getType(),
            'firstTranslationContent' => isset($translations[0]) ? $translations[0]->getContentHtml() : '',
            'firstTranslationType' => isset($translations[0]) ? $translations[0]->getType() : '',
            'translationCount' => count($translations),
            'translationIds' => $citation->getTranslationIdsString(),
        ];
        if ($citation->getSlip()->getType() === 'corpus') {
            $response['context'] = $context;
        } else {
            $response['preContextString'] = $citation->getPreContextHtml();
            $response['postContextString'] = $citation->getPostContextHtml();
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE);
        break;
    case "createCitation":
    case "saveCitation":
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode((new citationmutation($db))->saveCitation($citationInput, $action === 'createCitation'),
            JSON_INVALID_UTF8_SUBSTITUTE);
        break;
    case "attachCitation":
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode((new citationmutation($db))->attach(
            $citationInput['id'] ?? null, $citationInput['sourceSlipId'] ?? null, $citationInput['destinationSlipId'] ?? null
        ));
        break;
    case "deleteCitation":
        (new citationmutation($db))->deleteCitation($citationInput['id'] ?? null);
        break;
    case "createTranslation":
    case "saveTranslation":
    case "deleteTranslation":
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode((new citationmutation($db))->translation($action, $citationInput), JSON_INVALID_UTF8_SUBSTITUTE);
        break;
    case "loadTranslation":
        new workspacewrite($db, lockMembership: false);
        $translation = new translation($db, workspacewrite::id($citationInput['id'] ?? null));
        $citation = $translation->getCitation();
        echo json_encode(['type' => $translation->getType(), 'content' => $translation->getContentHtml(),
            'cid' => $citation->getId()], JSON_INVALID_UTF8_SUBSTITUTE);
        break;
    case "deleteSlips":
        collection::deleteSlips($citationInput['slipIds'] ?? null, $db);
        break;
    case "deleteEntries":
        echo json_encode(['response' => entries::deleteEntries($citationInput['entryIds'] ?? null, $db)]);
        break;
	case "loadSlipData":                             //this is only used externally as an API (by e.g. briathradan
		$result = collection::getSlipInfoBySlipId($_GET["id"], $db, $_GET["groupId"]);
		$slip = collection::getSlipBySlipId($_GET["id"], $db);
		$citations = $slip->getCitations();
		$citation = reset($citations);
        $translations = $citation ? $citation->getTranslations() : [];
        $slipInfo = $result[0];
        $slipInfo["context"] = $citation ? $citation->getContext() : null;
        $slipInfo["translation"] = isset($translations[0]) ? $translations[0]->getContentHtml() : '';
		echo json_encode($slipInfo);
		break;
	case "loadSenseData":                           //this is only used externally as an API (by e.g. briathradan
		$sense = new sense($db, $_GET["id"]);
		$senseHtml = sense::getSenseHtml($sense, $db);
		echo $senseHtml;
		break;
	case "createPaperSlip":
		$slip = new paper_slip(null, $_GET["entryId"], $_GET["wordform"], $db);
		echo json_encode(array("id" => $slip->getId(), "wordclass" => $slip->getWordClass(), "pos" => $slip->getPOS()));
		break;
	case "getPileCategoriesForNewWordclass":
        $slip = $db->transaction(function () use ($db) {
            slip::lockEditableRow($_GET['auto_id'] ?? null, $db);
            $slip = collection::getSlipBySlipId($_GET['auto_id'], $db, $_GET['pos'] ?? null);
            $oldEntryId = $slip->getEntryId();
            $slip->updateEntry($_GET["headword"], $_GET["wordclass"]);  //update entry with new wordclass
            $_GET["entryId"] = $slip->getEntryId();
            $slip->saveSlip($_GET);
            // check the old entry for this slip and delete if now empty
            if (entries::isEntryEmpty($oldEntryId, $db)) {
                entries::deleteEntry($oldEntryId, $db);
            }
            return $slip;
        });
        $piles = $slip->getUnusedPiles();
		$unusedPileInfo = array();
		foreach ($piles as $pile) {
			$unusedPileInfo[$pile->getId()] = array("name" => $pile->getName(), "description" => $pile->getDescription());
		}
		echo json_encode(array("entryId" => $slip->getEntryId(), "pileInfo" => $unusedPileInfo));
		break;
  case "saveSlip":
    try {
        $db->transaction(function () use ($db) {
            $slip = ($_POST['slipType'] ?? $_GET['slipType'] ?? '') === 'corpus'
                ? new corpus_slip($_POST['filename'] ?? null, $_POST['id'] ?? null, $_POST['auto_id'] ?? null,
                    $_POST['pos'] ?? null, $db, $_POST['wordform'] ?? null, $_POST['lemma'] ?? null)
                : new paper_slip($_POST['auto_id'] ?? null, $_POST['entryId'] ?? null, $_POST['wordform'] ?? null, $db);
            $slip->saveSlip($_POST);
        });
    } catch (\PDOException $error) {
        throw new RuntimeException('The slip changes could not be saved.', 500, $error);
    }
    echo "success";
    break;
  case "addTextIdToSlip":
		collection::addTextIdToSlip($_POST['slipId'] ?? $_GET['slipId'] ?? null, $_POST['textId'] ?? $_GET['textId'] ?? null, $db);
		echo json_encode(array("msg" => "success"));
		break;
  case "getSlipLinkHtml":
		$slipId = collection::slipExists($_SESSION["groupId"], $_GET["filename"], $_GET["id"], $db);
		$lemma = urldecode($_GET["lemma"]); // decode required for MSS weird chrs
		$data = $slipId
			? collection::getSlipInfoBySlipId($slipId, $db)[0]    //there is a slip so use the data
			: array("filename"=>$_GET["filename"], "id"=>$_GET["id"], "pos"=>$_GET["pos"], "lemma"=>$lemma, "wordform"=>$_GET["wordform"]);  //new slip
		echo collection::getSlipLinkHtml($data, null, $db);
		break;
  case "autoCreateSlips":
		$search = new corpus_search($_GET, false, $db);
		$results = $search->getDBResults();
		foreach ($results as $result) {
			if (!$result["auto_id"]) {
				new corpus_slip($result["filename"], $result["id"], "", $result["pos"], $db);
			}
		}
		echo json_encode(array("success" => true));
		break;
  case "saveSlipPile":
    $db->transaction(function () use ($db) {
        $stored = slip::lockEditableRow($_POST['slipId'] ?? null, $db);
        $pileId = $_POST['pileId'] ?? null;
        pilecategories::requireWorkspacePile($pileId, $db, (string)$stored['entry_id']);
        pilecategories::saveSlipPile($stored['auto_id'], $pileId, $db);
        collection::touchSlip($stored['auto_id'], $db);
    });
    echo "success";
    break;
  case "addPile":
    $pileId = $db->transaction(function () use ($db) {
        $stored = slip::lockEditableRow($_GET['slipId'] ?? null, $db);
        $pileId = pilecategories::addPile($_GET['name'], $_GET['description'], $stored['entry_id'], $db);
        pilecategories::saveSlipPile($stored['auto_id'], $pileId, $db);
        return $pileId;
    });
    echo json_encode(['pileId' => $pileId, 'pileDescription' => $_GET['description']]);
    break;
  case "editPile":
    $db->transaction(function () use ($db) {
        $slipId = $_GET['slipId'] ?? null;
        $stored = $slipId ? slip::lockEditableRow($slipId, $db) : null;
        $pileId = $_GET['id'] ?? null;
        pilecategories::requireWorkspacePile($pileId, $db, isset($stored['entry_id']) ? (string)$stored['entry_id'] : null);
        pilecategories::updatePile($pileId, $_GET['name'], $_GET['description'], $db);
        if ($stored !== null) {
            pilecategories::deleteSlipPile($stored['auto_id'], $pileId, $db);
            collection::touchSlip($stored['auto_id'], $db);
        }
    });
    break;
  case "getDictionaryResults":
    $locs = $_POST["locs"];
    $pagenum = $_POST["pageNumber"];
    $perpage = $_POST["pageSize"];
    $offset = $pagenum == 1 ? 0 : ($perpage * $pagenum) - $perpage;
    $locations = explode('|', $locs);
    $filename = "";
    $fileHandler = null;
    $results["hits"] = count($locations);
    $paginatedLocations = array_slice($locations, $offset, $perpage);
    foreach ($paginatedLocations as $location) {
      $elems = explode(' ', $location);
      $nextFilename = textidentifier::fromCorpusRef($elems[0]) . '.xml';
      if ($filename !== $nextFilename) {
        $filename = $nextFilename;
        $fileHandler = new xmlfilehandler($filename);
      }
      $context = $fileHandler->getContext($elems[1], 8, 8);
      $context["date"] = $elems[2];   //return the date of language
      $context["auto_id"] = $elems[3]; //return the auto_id (slip id)
      $context["title"] = str_replace("\\", " ", $elems[4]);   //return the title.
      $context["page"] = $elems[5]; //return the page no
      $context["tid"] = $elems[6];  //return the text ID
      $results["results"][] = $context;
    }
    echo json_encode($results);
    break;
case "getGrammarInfo":
		$grammarInfo = lemmas::getGrammarInfo($_GET["id"], $_GET["filename"]);
		echo json_encode($grammarInfo);
		break;
case "saveLemmaGrammar":
		echo lemmas::saveLemmaGrammar($_GET["id"], $_GET["filename"], $_GET["headwordId"],
			$_GET["slipId"], $_GET["grammar"]);
		break;
case "requestUnlock":
			collection::requestUnlock($_GET["slipId"]);
		break;
case "setGroup":
		users::updateGroupLastUsed($_GET["groupId"]);
		break;
case "createEntry":
		//creates an entry if the combination does not already exist
		$entry = entries::getEntryByHeadwordAndWordclass($_GET["headword"], $_GET["wordclass"], $db);
		echo json_encode(array("id" => $entry->getId()));
        break;
case "saveEntry":
		$entry = entries::getEntryById($_POST["id"], $db);
		$entry->setSubclass($_POST["subclass"]);
		$entry->setNotes($_POST["notes"]);
		$entry->setEtymology($_POST["etymology"]);
		$entry->saveEntry($db);
		break;
case "getSlowSearchResults":
		$slowSearch = new slow_search($_GET["id"], $db);
		$xpath = urldecode($_GET["xpath"]);
		$results = $slowSearch->search($xpath, $_GET["chunkSize"], $_GET["offsetFilename"], $_GET["offsetId"], $_GET["index"]);
		echo json_encode($results);
		break;
case "raiseIssue":
		$issue = new issue();
		$issue->init($_GET);
		if ($issue->save()) {
			$message = "Issue successfully recorded";
		} else {
			$message = "Error! Issue was not saved";
		}
		echo json_encode(array("message" => $message));
		break;
case "updateIssue":
		$issue = new issue($_GET["id"]);
		$issue->init($_GET);
		if ($issue->save()) {
			$message = "Issue successfully updated";
		} else {
			$message = "Error! Issue was not updated";
		}
		echo json_encode(array("message" => $message));
		break;
    case "createEmendation":
    case "updateEmendation":
    case "deleteEmendation":
    case "createDeletion":
    case "updateDeletion":
    case "deleteDeletion":
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode((new citationmutation($db))->annotation($action, $citationInput));
        break;
case "saveSense":
		$sense = new sense($db, $_POST["id"], $_POST["entryId"]);
		$sense->setLabel($_POST["label"]);
		$sense->setDefinition($_POST["definition"]);
		if ($_POST["parentId"]) {
			$sense->setSubsenseOf($_POST["parentId"]);
		}
		$sense->save();
		echo json_encode(array("id" => $sense->getId()));
		break;
case "getSenseInfo":
		$sense = new sense($db, $_GET["sid"]);
		$parentLabel = $sense->getParentSense() ? $sense->getParentSense()->getLabel() : null;
		echo json_encode(array("label" => $sense->getLabel(), "definition" => $sense->getDefinition(),
			"parentLabel" => $parentLabel));
		break;
case "swapSense":
		$sense = new sense($db, $_GET["sid"]);
		$swapId = $sense->swapSense($_GET["dir"]);
		$position = $sense->getSensePosition(); //whether this sense is first and/or last in the sort order
		$swapSense = new sense($db, $swapId);
		$swapPosition = $swapSense->getSensePosition();
		echo json_encode(array("id" => $swapId, "position" => $position, "swapPosition" => $swapPosition,
			"parentId" => $sense->getSubsenseOf()));
		break;
case "unassignSense":
        $slip = new slip($_POST['id'] ?? $_GET['id'] ?? null, $db);
		$slip->unassignSense();
		break;
case "editLemma":
        if (!users::canEditCorpus()) {
            throw new RuntimeException('Corpus editor access is required.', 403);
        }
        // The legacy UI sends these fields in the POST body.
        $edit = $_POST + $_GET;
        $id = xmlfilehandler::validateWordId($edit['id'] ?? null);
        $textId = textidentifier::requireNumericMetadataId($edit['textId'] ?? null);
        $fileHandler = new xmlfilehandler($textId.'.xml', getenv('MEANMA_CORPUS_XML_ROOT') ?: XML_FILEPATH);
        $xml = $fileHandler->getXml();
        $element = $xml->xpath("//dasg:w[@wid='{$id}' or @id='{$id}']")[0] ?? null;
        if ($element === null) {
            throw new RuntimeException('Corpus word not found.', 404);
        }
        $element['lemma'] = $edit['lemma'];
        $element['pos'] = $edit['pos'];
        $newForm = '';
        if (($edit['split'] ?? null) == 1) {
            unset($element['lemma']);
            $element->children()[0] = '';   //delete the existing wordform
            foreach ($edit['lemmas'] as $key => $lemma) {
                $form = $edit['forms'][$key];
                $newForm .= $form;
                $newForm = $element->addChild('form', $form);
                $newForm['lemma'] = $lemma;
            }
            $element = $newForm;
        }
        $saved = $xml->asXML($fileHandler->getPath());
        header('Content-Type: application/json');
        echo json_encode(['saved' => $saved]);
        break;

    case "search":
        $search = new corpus_search($_GET, true, $db);
        $results = $search->getDBResults();
        /*foreach ($results as $result) {
            $fh = new XMLFileHandler($result["filename"]);
            $id = $result["id"];
            $result["context"] = $fh->getContext($id, 12, 12);
        }*/
        echo json_encode($results);
        break;
    case "xsearch":                     // the newer XML search with eXist
        $search = new xsearch($db->getDatabaseHandle());
        $results = $search->getResults($_POST + $_GET);
        echo $results;
        break;
    case "getCombinedMetadata":     // fetch the extra text and slip metadata required for search results from EB API
        $input = json_decode(file_get_contents('php://input'));
        if (!is_object($input)) {
            throw new InvalidArgumentException('Invalid metadata request.');
        }
        $input = (array)$input;
        $tids = $input['tids'] ?? [];
        $wids = $input['wids'] ?? [];
        if (!is_array($tids) || !is_array($wids)) {
            throw new InvalidArgumentException('Invalid metadata request.');
        }
        $supportedIds = [];
        $unavailable = [];
        foreach ($tids as $value) {
            $id = textidentifier::fromCorpusRef($value);
            if (str_contains($id, '-') && !textidentifier::supportsChildMetadata($db->getDatabaseHandle())) {
                $unavailable[] = $id;
            } else {
                $supportedIds[] = $id;
            }
        }
        $wids = array_map([xmlfilehandler::class, 'validateWordId'], $wids);

        $textMeta = [];
        $slipMeta = [];

        if ($supportedIds !== []) {
            $placeholders = implode(',', array_fill(0, count($supportedIds), '?'));
            $sql = "SELECT id AS tid, date, date_display, title, short_title, filepath FROM text WHERE id IN ($placeholders)";
            foreach ($db->fetchAssoc($sql, $supportedIds) as $row) {
                $row['tid'] = (string)$row['tid'];
                if (in_array($row['tid'], $supportedIds, true)) {
                    $row['date_display_html'] = $row['date_display'] === null ? null : displaydate::html($row['date_display']);
                    $textMeta[] = $row;
                }
            }
        }

        if (!empty($wids)) {
            $placeholders = implode(',', array_fill(0, count($wids), '?'));
            $sql = "SELECT s.auto_id, s.id, s.text_id, s.filename, s.wordform
                    FROM slips s JOIN entry e ON e.id = s.entry_id
                    WHERE e.group_id = ? AND s.id IN ($placeholders)";
            $slipMeta = $db->fetchAssoc($sql, [$_SESSION['groupId'], ...$wids]);
        }

        header('Content-Type: application/json');
        echo json_encode([
            'textMeta' => $textMeta,
            'slipMeta' => $slipMeta,
            'unavailableTextIds' => array_values(array_unique($unavailable))]);
        break;
    case "getResultContext":
        $id = xmlfilehandler::validateWordId($_GET['wid'] ?? null);
        $fh = new xmlfilehandler($_GET['filename'] ?? null);
        echo json_encode($fh->getContext($id, 12, 12));
        break;
    case "getFrequencies":
        security::requireMethod('GET');
        session_write_close();
        header('Content-Type: application/json; charset=utf-8');

        try {
            $params = array_intersect_key($_GET, array_flip(['type', 'pos', 'min', 'max', 'start', 'limit', 'order']));
            $result = (new frequency())->getResults($params, frequency::requestDeadline());
            echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\DomainException $exception) {
            http_response_code(400);
            echo json_encode(['error' => $exception->getMessage()]);
        } catch (RuntimeException $exception) {
            http_response_code($exception->getCode() === 504 ? 504 : 502);
            echo json_encode(['error' => $exception->getMessage()]);
        }
        break;
    default:
		echo json_encode(array("error"=>"undefined action"));
}
} catch (\PDOException $exception) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'The database operation could not be completed.']);
} catch (InvalidArgumentException | RuntimeException $exception) {
    $status = $exception instanceof InvalidArgumentException ? 400 : $exception->getCode();
    if (!in_array($status, [400, 403, 404, 409, 500], true)) {
        throw $exception;
    }
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['error' => $exception->getMessage()]);
}
