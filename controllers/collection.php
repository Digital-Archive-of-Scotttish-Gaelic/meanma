<?php

namespace controllers;
use views, models;

class collection
{
	private $_db;

	public function __construct() {
		if (!$this->_db) {
			$this->_db = new models\database();
		}
	}

	public function run($action) {

  	$id = isset($_GET["id"]) ? $_GET["id"] : "0";
  	$type = isset($_GET["type"]) ? $_GET["type"] : "corpus";

    switch ($action) {
	    case "browse":
		    $view = new views\collection();
		    $view->show($action, $type);  //corpus or paper
		    break;
	    case "edit":
		    if (!$id) {
			    http_response_code(400);
			    echo 'A slip identifier is required';
			    break;
		    }
		    try {
			    $slip = models\collection::getSlipBySlipId($id, $this->_db, $_GET['pos'] ?? null);
		    } catch (\InvalidArgumentException | \RuntimeException $exception) {
			    $status = $exception instanceof \InvalidArgumentException ? 400 : $exception->getCode();
			    if (!in_array($status, [400, 404, 409], true)) {
				    throw $exception;
			    }
			    http_response_code($status);
			    echo models\security::escape($exception->getMessage());
			    break;
		    }
		    $view = new views\slip($slip);
		    $view->show("edit");
	    	break;
	    case "add":
			try {
				$slip = new models\corpus_slip(
					$_GET['filename'] ?? null, $_GET['wid'] ?? null, null, $_GET['pos'] ?? null,
					$this->_db, $_GET['wordform'] ?? null, $_GET['headword'] ?? null
				);
			} catch (\InvalidArgumentException | \RuntimeException $exception) {
				$status = $exception instanceof \InvalidArgumentException ? 400 : $exception->getCode();
				if (!in_array($status, [400, 404, 409, 500], true)) {
					throw $exception;
				}
				http_response_code($status);
				echo models\security::escape($exception->getMessage());
				break;
			}
	    	$view = new views\slip($slip);
	    	$view->show("edit");
	    	break;
    }
  }
}
