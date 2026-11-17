<?php

namespace models;

class collection
{
  /**
   * Get the slip info required for a browse table from the DB
   *
   * @return array of DB results
   */
  public static function getAllSlipInfo($offset = 0, $limit = 10, $search = "", $sort = "headword", $order = "ASC",
                                        $type = "corpus", $db) {
  	$sort = empty($sort) ? "headword" : $sort;
  	$order = empty($order) ? "asc" : $order;
  	if (stristr("'", $sort) || stristr('"', $sort)) {
  		echo json_encode(array("error" => "invalid sort param"));
  		return false;   //possible attack
	  }
  	if ($order != "asc" AND $order != "desc") {
		  echo json_encode(array("error" => "invalid order param"));
  		return false;   //possible attack
	  }
  	$params = array(":limit" => (int)$limit, ":offset" => (int)$offset);
    $dbh = $db->getDatabaseHandle();
    try {
    	$whereCondition = $type == "paper" ? "filename = '' AND" : ""; //paper slips have no filename
			$whereClause = "WHERE {$whereCondition} group_id = {$_SESSION["groupId"]} ";
			if (mb_strlen($search) > 1) {     //there is a search to run
				$wordformField =  "s.wordform";
				$sth = $dbh->prepare("SET @search = :search");  //set a MySQL variable for the searchterm
				$sth->execute(array(":search" => "%{$search}%"));
				$whereClause .= <<<SQL
					AND (auto_id LIKE @search	
            	OR headword LIKE @search
            	OR {$wordformField} LIKE @search
            	OR firstname LIKE @search
            	OR lastname LIKE @search
							OR wordclass LIKE @search)
SQL;
			}
	    $dbh->setAttribute( \PDO::ATTR_EMULATE_PREPARES, false );
			$sql = "";
			if ($type == "corpus") {      //this is a corpus slip query
				$sql = <<<SQL
					SELECT SQL_CALC_FOUND_ROWS s.filename as filename, s.id as id, auto_id, s.wordform AS wordform,
					      firstname, lastname, t.date AS date_internal, date_display AS date_display, t.title, 
					      CONCAT(firstname, ' ', lastname) as fullname, locked, e.id AS entryId,
             		 s.lastUpdated as lastUpdated, updatedBy, wordclass, e.headword as headword
            FROM slips s
            
SQL;
			} else {        //this is a paper slip query
				$sql = <<<SQL
					SELECT SQL_CALC_FOUND_ROWS auto_id, s.wordform AS wordform, firstname, lastname, t.title, 
					       date_display AS date_display, t.date AS date_internal,
                CONCAT(firstname, ' ', lastname) as fullname, locked, e.id AS entryId,
             		s.lastUpdated as lastUpdated, updatedBy, wordclass, e.headword as headword
            FROM slips s
SQL;
			}
	    $sql .= <<<SQL
            JOIN entry e ON e.id = s.entry_id
						JOIN text t ON t.id = s.text_id
                            AND (s.text_id NOT LIKE '%-%' OR CAST(t.id AS CHAR) = s.text_id)
            LEFT JOIN user u ON u.email = s.ownedBy
            {$whereClause}
            ORDER BY {$sort} {$order}
            LIMIT :limit OFFSET :offset;
SQL;
			$sth = $dbh->prepare($sql);
      $sth->execute($params);
      $rows = $sth->fetchAll(\PDO::FETCH_ASSOC);
      $hits = $db->fetch("SELECT FOUND_ROWS() as hits;");
      foreach ($rows as $index => $slip) {
      	$slipId = $slip["auto_id"];
      	//get the categories
	      $sql = <<<SQL
					SELECT name, description, se.id as senseId
						FROM sense se
						LEFT JOIN slip_sense ss ON ss.sense_id = se.id
						WHERE slip_id = :slipId
SQL;
	      $senseRows = $db->fetch($sql, array(":slipId" => $slipId));
	      foreach ($senseRows as $sense) {
	      	$rows[$index]["senses"] .= <<<HTML
						<span class="badge badge-success senseBadge" data-slip-id="{$slipId}" data-sense="  {$sense["senseId"]}"
							data-toggle="modal" data-target="#senseModal" data-sense-description="{$sense["description"]}"
							data-title="{$sense["description"]}" data-sense-name="{$sense["name"]}">
							{$sense["name"]}</span>
HTML;
	      }

	      //get the morph data
	      $sql = <<<SQL
					SELECT value
						FROM slipMorph sm
						LEFT JOIN slips s ON sm.slip_id = auto_id
						WHERE slip_id = :slipId
SQL;
	      $morphRows = $db->fetch($sql, array(":slipId" => $slipId));
	      foreach ($morphRows as $morph) {
		      $rows[$index]["morph"] .= '<span class="badge badge-secondary">' . $morph["value"] . '</span> ';
	      }
	      $checked = in_array($slipId, $_SESSION["printSlips"]) ? "checked" : "";
				$rows[$index]["printSlip"] = <<<HTML
					<input type="checkbox" class="chooseSlip" {$checked} id="printSlip_{$slipId}"> 
HTML;
				$rows[$index]["deleteSlip"] = <<<HTML
					<input type="checkbox" class="markToDelete" id="deleteSlip_{$slipId}"> 
HTML;
				$headword = $slip["headword"] ? $slip["headword"] : $slip["lemma"]; //if there is an entry then use its hw
	                                                                    //otherwise use the default DB lemma
      	//create the slip link code
	      $slipUrl = <<<HTML
                <a href="#" class="slipLink2"
                    data-toggle="modal" data-target="#slipModal"
                    data-auto_id="{$slip["auto_id"]}"
                    data-headword="{$headword}"
                    data-wordform="{$slip["wordform"]}"
                    data-pos="{$slip["pos"]}"
                    data-id="{$slip["id"]}"
                    data-filename="{$slip["filename"]}"
                    data-date_internal="{$slip["date_internal"]}"
                    data-title="{$slip["title"]}"
                    data-page="{$slip["page"]}"
                    data-resultindex="-1"
                    data-entryid="{$slip["entryId"]}"
                    title="view slip {$slip["auto_id"]}">
                    {$slip["auto_id"]}
                </a>
HTML;
	      $rows[$index]["auto_id"] = $slipUrl;
      }
      return array("total"=>(int)$hits[0]["hits"], "totalNotFiltered"=>count($rows), "rows"=>$rows);
    } catch (\PDOException $e) {
      echo $e->getMessage();
    }
  }

  /*
  public static function getAllPaperSlipInfo($offset = 0, $limit = 10, $search = "", $sort = "headword", $order = "ASC", $db) {
	  $sort = empty($sort) ? "headword" : $sort;
	  $order = empty($order) ? "asc" : $order;
	  if (stristr("'", $sort) || stristr('"', $sort)) {
		  echo json_encode(array("error" => "invalid sort param"));
		  return false;   //possible attack
	  }
	  if ($order != "asc" AND $order != "desc") {
		  echo json_encode(array("error" => "invalid order param"));
		  return false;   //possible attack
	  }
	  $params = array(":limit" => (int)$limit, ":offset" => (int)$offset);
	  $dbh = $db->getDatabaseHandle();
	  try {
		  $whereClause = "WHERE filename = '' AND (group_id = {$_SESSION["groupId"]}) ";    //paper slips do not have a filename
		  if (mb_strlen($search) > 1) {     //there is a search to run
			  $sth = $dbh->prepare("SET @search = :search");  //set a MySQL variable for the searchterm
			  $sth->execute(array(":search" => "%{$search}%"));
			  $whereClause .= <<<SQL
					AND (auto_id LIKE @search	
							OR headword LIKE @search
            	OR wordform LIKE @search
            	OR firstname LIKE @search
            	OR lastname LIKE @search
							OR wordclass LIKE @search)
SQL;
		  }
		  $dbh->setAttribute( \PDO::ATTR_EMULATE_PREPARES, false );
		  $sql = <<<SQL
        SELECT SQL_CALC_FOUND_ROWS auto_id, s.wordform AS wordform, firstname, lastname,
                CONCAT(firstname, ' ', lastname) as fullname, locked,
             		s.lastUpdated as lastUpdated, updatedBy, wordclass, e.headword as headword, e.id AS entryId
            FROM slips s
            JOIN entry e ON e.id = s.entry_id
            LEFT JOIN user u ON u.email = s.ownedBy
            {$whereClause}
            ORDER BY {$sort} {$order}
            LIMIT :limit OFFSET :offset;
SQL;
		  $sth = $dbh->prepare($sql);
		  $sth->execute($params);
		  $rows = $sth->fetchAll(\PDO::FETCH_ASSOC);
		  $hits = $db->fetch("SELECT FOUND_ROWS() as hits;");
		  foreach ($rows as $index => $slip) {
			  $slipId = $slip["auto_id"];
			  //get the categories
			  $sql = <<<SQL
					SELECT name, description, se.id as senseId
						FROM sense se
						LEFT JOIN slip_sense ss ON ss.sense_id = se.id
						WHERE slip_id = :slipId
SQL;
			  $senseRows = $db->fetch($sql, array(":slipId" => $slipId));
			  foreach ($senseRows as $sense) {
				  $rows[$index]["senses"] .= <<<HTML
						<span class="badge badge-success senseBadge" data-slip-id="{$slipId}" data-sense="  {$sense["senseId"]}"
							data-toggle="modal" data-target="#senseModal" data-sense-description="{$sense["description"]}"
							data-title="{$sense["description"]}" data-sense-name="{$sense["name"]}">
							{$sense["name"]}</span>
HTML;
			  }

			  //get the morph data
			  $sql = <<<SQL
					SELECT value
						FROM slipMorph sm
						LEFT JOIN slips s ON sm.slip_id = auto_id
						WHERE slip_id = :slipId
SQL;
			  $morphRows = $db->fetch($sql, array(":slipId" => $slipId));
			  foreach ($morphRows as $morph) {
				  $rows[$index]["morph"] .= '<span class="badge badge-secondary">' . $morph["value"] . '</span> ';
			  }
			  $checked = in_array($slipId, $_SESSION["printSlips"]) ? "checked" : "";
			  $rows[$index]["printSlip"] = <<<HTML
					<input type="checkbox" class="chooseSlip" {$checked} id="printSlip_{$slipId}"> 
HTML;
			  $rows[$index]["deleteSlip"] = <<<HTML
					<input type="checkbox" class="markToDelete" id="deleteSlip_{$slipId}"> 
HTML;
			  $headword = $slip["headword"] ? $slip["headword"] : $slip["lemma"]; //if there is an entry then use its hw
			  //otherwise use the default DB lemma
			  //create the slip link code
			  $slipUrl = <<<HTML
                <a href="#" class="slipLink2"
                    data-toggle="modal" data-target="#slipModal"
                    data-auto_id="{$slip["auto_id"]}"
                    data-headword="{$headword}"
                    data-pos="{$slip["pos"]}"
                    data-id="{$slip["id"]}"
                    data-xml="{$slip["filename"]}"
                    data-uri="{$slip["uri"]}"
                    data-date="{$slip["date_of_lang"]}"
                    data-title="{$slip["title"]}"
                    data-page="{$slip["page"]}"
                    data-resultindex="-1"
                    data-entryid="{$slip["entryId"]}"
                    title="view slip {$slip["auto_id"]}">
                    {$slip["auto_id"]}
                </a>
HTML;
			  $rows[$index]["auto_id"] = $slipUrl;
		  }
		  return array("total"=>(int)$hits[0]["hits"], "totalNotFiltered"=>count($rows), "rows"=>$rows);
	  } catch (\PDOException $e) {
		  echo $e->getMessage();
	  }
  }
*/

  public static function slipExists($groupId, $filename, $id, $db) {
	  $sql = <<<SQL
      SELECT auto_id, s.filename, s.id FROM slips s
        JOIN entry e ON s.entry_id = e.id
        WHERE e.group_id = :groupId AND s.filename = :filename AND s.id = :id
SQL;
	  $results =$db->fetch($sql, array(":groupId"=>$groupId, ":filename"=>$filename, ":id"=>$id));
	  foreach ($results as $row) {
		  if ($row['filename'] === $filename && $row['id'] === $id) {
			  return $row['auto_id'];
		  }
	  }
	  return false;
  }

	/**
	 * Gets slip info from the DB
	 * @param $slipId
	 * @param $db the current models\database object
	 * @param $groupId a workspace/group ID passed through an API call
	 * @return array of DB results
	 */
	public static function getSlipInfoBySlipId($slipId, $db, $groupId = null) {
		if ($groupId) {
			$_SESSION["groupId"] = $groupId; //used in API calls to MEANMA for other apps (such as briathradan)
		}
		$slipInfo = array();
		$sql = <<<SQL

            SELECT s.filename as filename, s.id as id, auto_id,
                          date, starred, t.id AS tid, entry_id, 
                          e.headword AS headword, t.date_display AS date_display, t.date_publication AS 
                                date_publication, t.date AS date_internal, t.reference AS referenceTemplate
                      FROM slips s
                      JOIN entry e ON e.id = s.entry_id
                      
                      JOIN text t ON (s.text_id LIKE '%-%' AND t.id = s.text_id AND CAST(t.id AS CHAR) = s.text_id)
                          OR (s.text_id NOT LIKE '%-%' AND s.filename = t.filepath)
                      WHERE group_id = :groupId AND s.auto_id = :slipId AND s.filename <> ''
SQL;

		$params = [':slipId' => $slipId, ':groupId' => $_SESSION['groupId']];
		$slipInfo = $db->fetch($sql, $params);
		//check if slip info is populated. if it is this is a corpus slip, if not then it's a paper slip
		if ($slipInfo) {
			return $slipInfo;         //corpus slip
		}
		$sql = <<<SQL
			SELECT auto_id, starred, t.id AS tid, entry_id, e.headword AS headword, 
					date_display as date_display, t.date_publication AS date_publication, date AS date_internal, t.reference AS 
					referenceTemplate
				FROM slips s JOIN entry e ON e.id = s.entry_id
				JOIN text t ON s.text_id = t.id AND s.text_id = CAST(t.id AS CHAR)
				WHERE group_id = :groupId AND s.auto_id = :slipId
SQL;
		$slipInfo = $db->fetch($sql, $params);
		return $slipInfo;
	}

	public static function getEntryIdBySlipId($slipId, $db) {
		$sql = <<<SQL
			SELECT entry_id FROM slips s 
				WHERE auto_id = :id
SQL;
		$result = $db->fetch($sql, array(":id" => $slipId));
		return $result[0]["entry_id"];
	}

	/**
	 * Gets slip from DB info
	 * @param $slipId
	 * @param $db the current models\database object
	 * @return corpus_slip object or paper_slip object
	 */
	public static function getSlipBySlipId($slipId, $db, $pos = null) {
		$sql = <<<SQL
      SELECT s.filename, s.id AS wid, s.entry_id, s.wordform
        FROM slips s JOIN entry e ON e.id = s.entry_id
        WHERE s.auto_id = :slipId AND e.group_id = :groupId
SQL;
		$result = $db->fetch($sql, [':slipId' => $slipId, ':groupId' => $_SESSION['groupId']]);
		if (!$result) {
			throw new \RuntimeException('Slip not found in this workspace.', 404);
		}
		$row = $result[0];
		return $row['filename'] !== ''
			? new corpus_slip($row['filename'], $row['wid'], $slipId, $pos, $db)
			: new paper_slip($slipId, $row['entry_id'], $row['wordform'], $db);
	}

	/**
	 * Runs query to fetch citation IDs for given slip required for citation display
	 * Returns only the first 'form', 'sense', and 'draft' type citation IDs for efficiency
	 * @param $slipId
	 * @param $db
	 * @return array : associative array of citation IDs keyed by citation type
	 */
	public static function getCitationIdsForSlip($slipId, $db) {
		$citationIds = array();
		$sql = <<<SQL
			SELECT sc.citation_id as cid, c.type as type FROM slip_citation sc
				JOIN citation c ON c.id = sc.citation_id
				WHERE slip_id = :slipId
SQL;
		$results = $db->fetch($sql, array(":slipId" => $slipId));
		foreach ($results as $row) {
			if (empty($citationIds["sense"]) && $row["type"] == "sense") {
				$citationIds["sense"] = $row["cid"];
			} else if (empty($citationIds["form"]) && $row["type"] == "form") {
				$citationIds["form"] = $row["cid"];
			} else {
				$citationIds["draft"] = $row["cid"];
			}
		}
		return $citationIds;
	}

	public static function getWordformBySlipId($slipId) {
		$db = new database();
		$sql = <<<SQL
			SELECT l.wordform AS wordform FROM lemmas l
				JOIN slips s ON s.filename = l.filename AND s.id = l.id
				WHERE s.auto_id = :slipId
SQL;
		$results = $db->fetch($sql, array(":slipId"=>$slipId));
		return $results[0]["wordform"];
	}


    public static function deleteSlips($slipIds, $db): array {
        return (new citationmutation($db))->deleteBatch($slipIds);
    }

	/**
	 * Used via AJAX to add a text ID to a new paper slip
	 * @param $slipId
	 * @param $textId
	 * @param $db
	 */
	public static function addTextIdToSlip($slipId, $textId, $db) {
		if ((!is_string($slipId) && !is_int($slipId)) || !preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$slipId)) {
			throw new \InvalidArgumentException('Invalid slip identifier.');
		}
		try {
			$db->transaction(function () use ($slipId, $textId, $db) {
				$textId = textidentifier::forMetadata($textId, $db->getDatabaseHandle());
				$stored = slip::lockEditableRow($slipId, $db);
				if ($stored['filename'] !== '') {
					throw new \RuntimeException('Paper slip not found in this workspace.', 404);
				}
				$textId = textidentifier::existingMetadataId($textId, $db, true);
				$db->exec('UPDATE slips SET text_id = ? WHERE auto_id = ?', [$textId, $slipId]);
			});
		} catch (\PDOException $error) {
			throw new \RuntimeException('The slip text assignment could not be saved.', 500, $error);
		}
	}

	/**
	 * Gets morph info from the DB to populate an Entry with data required for citations
	 * @param $slipId
	 * @return array of DB results
	 */
	public static function getSlipMorphBySlipId($slipId, $db) {
		$morphInfo = array();
		$dbh = $db->getDatabaseHandle();
		try {
			$sql = <<<SQL
        SELECT relation, value
        	FROM slipMorph
        	WHERE slip_id = :slipId
SQL;
			$sth = $dbh->prepare($sql);
			$sth->execute(array(":slipId"=>$slipId));
			while ($row = $sth->fetch()) {
				$morphInfo[$row["relation"]] = $row["value"];
			}
			return $morphInfo;
		} catch (\PDOException $e) {
			echo $e->getMessage();
		}
	}

	/**
	 * Gets slip info from the DB to populate an Entry with data required for citations
	 * @param $lemma
	 * @param $wordclass
	 * @param $category : the sense category
	 * @return array of DB results
	 */
	/*public static function getSlipsBySenseCategory($lemma, $wordclass, $category) {
		$slipInfo = array();
		$db = new database();
		$dbh = $db->getDatabaseHandle();
		try {
			$sql = <<<SQL
        SELECT s.filename as filename, s.id as id, auto_id, pos, lemma, preContextScope, postContextScope,
                translation, wordform, date_of_lang, title, page
            FROM slips s
            JOIN lemmas l ON s.filename = l.filename AND s.id = l.id
            JOIN senseCategory sc on sc.slip_id = auto_id
            WHERE group_id = {$_SESSION["groupId"]} AND lemma = :lemma AND wordclass = :wordclass AND sc.category = :category 
            ORDER BY auto_id ASC
SQL;
			$sth = $dbh->prepare($sql);
			$sth->execute(array(":lemma"=>$lemma, ":wordclass"=>$wordclass, ":category"=>$category));
			while ($row = $sth->fetch()) {
				$slipInfo[] = $row;
			}
			return $slipInfo;
		} catch (\PDOException $e) {
			echo $e->getMessage();
		}
	}*/

	/**
	 * Sends an email to slip owner to request a slip unlock
	 * @param $slipId
	 */
	public static function requestUnlock($slipId) {
		$superusers = users::getAllSuperusers();
		$user = users::getUser($_SESSION["user"]);
		$slip = self::getSlipInfoBySlipId($slipId)[0];
		$editUrl = "https://dasg.ac.uk/gadelica/corpas/code/index.php?m=collection&a=edit";
		$editUrl .= <<<HTML
			&filename={$slip["filename"]}&wid={$slip["id"]}&headword={$slip["lemma"]}&pos={$slip["pos"]}&id={$slipId}
HTML;
		foreach ($superusers as $superuser) {
			$emailText = <<<HTML
				<p>Dear {$superuser->getFirstName()},</p>
				<p>{$user->getFirstName()} {$user->getLastName()} has requested that slip #{$slipId} be unlocked.</p>
				<p>You can view and update the slip <a href="{$editUrl}">here</a></p>
				<p>If you have received this email in error or have any other queries please contact <a title="Email DASG" href="mailto:mail@dasg.ac.uk">mail@dasg.ac.uk</a>.</p>	
				<p>Kind regards</p>
				<p>The DASG team</p>
HTML;
			$email = new email($superuser->getEmail(), "Slip Unlock Request", $emailText, "mail@dasg.ac.uk");
			$email->send();
		}
	}

  /**
   * Updates user and date columns
   */
  public static function touchSlip($slipId, database $db) {
    $sql = <<<SQL
    	UPDATE slips SET updatedBy = :user WHERE auto_id = :slipId
SQL;
    $db->exec($sql, array(":user"=>$_SESSION["user"], ":slipId"=>$slipId));
  }

  public static function writeSlipDiv() {
    echo <<<HTML
        <div class="modal fade" id="slipModal" tabindex="-1" role="dialog">
          <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
              <div class="modal-header">
                <h5 class="modal-title" id="exampleModalLabel">Modal title</h5>
                <span style="float:right;" id="slipChecked"></span>
                <span class="text-muted" style="float:right;" id="slipNo">§</span>          
              </div>
              <div class="modal-body">
              </div>
              <div class="modal-footer">
                <a id="lockedBtn" data-toggle="tooltip" data-owner="" data-slipid="" title="Slip is locked - click to request unlock" class="d-none lockBtn locked btn btn-large btn-danger" href="#">
                  <i class="fa fa-lock" aria-hidden="true"></i></a>
                <a data-toggle="tooltip" title="Slip is unlocked" class="d-none lockBtn unlocked btn btn-large btn-success" href="#">
                  <i class="fa fa-unlock" aria-hidden="true"></i></a>
                <button type="button" class="btn btn-secondary" data-dismiss="modal">close</button>
                <button type="button" id="editSlip" class="btn btn-primary">edit</button>
                <input type="hidden" id="slipFilename">
                <input type="hidden" id="slipId">
                <input type="hidden" id="auto_id">
                <input type="hidden" id="entryId">
                <input type="hidden" id="slipPOS">
              </div>
            </div>
          </div>
        </div>

HTML;
  }

  public static function getSlipLinkHtml($data, $index = null, $db) {


	  $slipUrl = "#";
	  $slipClass = "slipLink2";
	  $modalCode = "";
	  $lemma = $data['lemma'] ?? $data['headword'] ?? '';
	  $slipId = self::slipExists($_SESSION["groupId"], $data["filename"], $data["id"], $db);  //check if there is a slip for this group
	  if ($slipId) {
		  $slipLinkText = "view";
		  $createSlipStyle = "";
		  $modalCode = 'data-toggle="modal" data-target="#slipModal"';
		  $dataUrl = "";
	  } else {    //there is no slip so show link for adding one
		  $dataUrl = 'index.php?' . http_build_query([
			  'm' => 'collection', 'a' => 'add', 'filename' => $data['filename'], 'wid' => $data['id'],
			  'headword' => $lemma, 'pos' => $data['pos'] ?? '', 'wordform' => $data['wordform'] ?? '',
		  ], '', '&', PHP_QUERY_RFC3986);
		  $slipLinkText = "add";
		  $createSlipStyle = "createSlipLink";
		  $slipClass = "editSlipLink";
	  }
	  $dataUrl = security::escape($dataUrl);
	  $lemma = security::escape($lemma);
	  $wordform = security::escape($data['wordform'] ?? '');
	  $pos = security::escape($data['pos'] ?? '');
	  $wid = security::escape($data['id']);
	  $filename = security::escape($data['filename']);
	  $uri = security::escape($data['context']['uri'] ?? '');
	  $date = security::escape($data['date_internal'] ?? '');
	  $page = security::escape($data['page'] ?? '');
	  $index = security::escape($index);
	  $html = <<<HTML
        <a href="{$slipUrl}" data-url="{$dataUrl}" class="{$slipClass} {$createSlipStyle}"
            {$modalCode}
            data-auto_id="{$slipId}"
            data-headword="{$lemma}"
            data-wordform="{$wordform}"
            data-pos="{$pos}"
            data-id="{$wid}"
            data-filename="{$filename}"
            data-uri="{$uri}"
            data-date="{$date}"
            data-page="{$page}"
            data-resultindex="{$index}">
            {$slipLinkText}
        </a>
HTML;
  	return $html;
  }
}
