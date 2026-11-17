<?php

namespace controllers;
use InvalidArgumentException, RuntimeException, models, views;

class corpus
{
    private $_db;

    public function __construct()
    {
        $_GET["pp"] = ($_GET["pp"] ?? null) ?: 10; // number of results per page
        $_GET["page"] = ($_GET["page"] ?? null) ?: 1; // results page number
        if (!$this->_db) {
            $this->_db = new models\database();
        }
    }

    public function run($action)
    {
        try {
            $id = $_GET['id'] ?? '0'; // The virtual corpus root.
            if ($id !== '0') {
                $id = $action === 'xsearch'
                    ? models\textidentifier::fromCorpusRef($id)
                    : models\textidentifier::forMetadata($id, $this->_db->getDatabaseHandle());
            }
            $_GET['id'] = $id;
            // The Manuscripts workspace defaults to its parent in the browse view.
            if (($_SESSION['groupId'] ?? null) == 4 && $id === '0' && $action !== 'xsearch') {
                $id = '804';
            }
            $this->runForText($action, $id);
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            echo models\security::escape($exception->getMessage());
        } catch (RuntimeException $exception) {
            if (!in_array($exception->getCode(), [404, 409, 500], true)) {
                throw $exception;
            }
            http_response_code($exception->getCode());
            echo models\security::escape($exception->getMessage());
        }
    }

    private function runForText($action, string $id): void
    {
        switch ($action) {
            case "browse":
                $model = new models\corpus_browse($id, $this->_db);
                $view = new views\corpus_browse($model);
                $view->show();
                break;
            case "search":
                $model = new models\corpus_search($_GET, true, $this->_db);
                $view = new views\corpus_search($model, $this->_db);
                $view->show();
                break;
            case "xsearch":
                if (isset($_GET["q"])) {    //query, so show the search results
                    $params["q"] = htmlspecialchars($_GET["q"]);
                    $params["mode"] = htmlspecialchars($_GET["mode"]);
                    $params["order"] = in_array($_GET["order"] ?? '', ['native', 'chronological'], true)
                        ? $_GET["order"]
                        : 'chronological';
                    $scope = (new models\corpussearchscope(
                        $this->_db->getDatabaseHandle(),
                        stringMetadataIds: models\xsearch::exactTextSearchEnabled()
                    ))
                        ->resolve($id, $_GET['selectedDates'] ?? null);
                    $params['text'] = implode(',', $scope ?? []);
                    $noMatchingTexts = $scope === [];
                    if (!$noMatchingTexts) {
                        models\collection::writeSlipDiv();
                    }
                    require_once 'views/xsearch-results.php';
                } else {                    //no query, so show the search form
                    $minMaxDates = models\corpus_search::getMinMaxDates();
                    $districts = $id === '0' ? models\districts::getAllDistrictsInfo() : [];
                    $distinctPOS = models\partofspeech::getAllLabels();
                    $this->writeSubHeading();
                    require_once 'views/xsearch-form.php';
                }
                break;
            case "edit":
                $model = new models\corpus_browse($id, $this->_db);
                $view = new views\corpus_browse($model);
                $view->show("edit");
                break;
            case "save":
                $model = new models\corpus_browse($id, $this->_db);
                $savedId = $model->save($_POST);
                $model = new models\corpus_browse($savedId, $this->_db);
                $view = new views\corpus_browse($model, $this->_db);
                $view->show();
                break;
            case "generate":
                $model = new models\corpus_generate($id, $this->_db);
                $view = new views\corpus_generate($model);
                $view->show();
                break;
            case "slow_search":
                $model = new models\slow_search($id, $this->_db);
                $view = new views\slow_search($model);
                $view->show($_GET["xpath"]);
                break;
        }
    }

    private function _assembleTextList($q) {
        if ($q["allDistricts"] == "") {      //limit search by geographical origins (district)
            $districts = $q["district"];    //an array of integers

        }

        //$textModel = new models\text();
        // $texts = DynamicModel::where($this->_db->getDatabaseHandle(), 'corpus_text', ['date of edition > 1990']);
    }

    protected function writeSubHeading() {
        $user = models\users::getUser($_SESSION["user"]);
        $textId = models\security::escape($_GET['id']);
        $urlId = rawurlencode($_GET['id']);
        if ($_GET["id"]) {    //if this is a subtext don't write the date range block
            $dateRangeBlock = $districtBlock = "";
        }
        echo <<<HTML
	    	<ul class="nav nav-pills nav-justified" style="padding-bottom: 20px;">
HTML;
        if ($_GET["id"]=="0") {
            echo <<<HTML
			  <li class="nav-item"><a class="nav-link" href="?m=corpus&a=browse&id=0">view corpus</a></li>
			  <li class="nav-item"><div class="nav-link active">searching corpus</div></li>
HTML;
            if ($user->getSuperuser()) {
                echo <<<HTML
				  <li class="nav-item"><a class="nav-link" href="?m=corpus&a=edit&id=0">add text</a></li>
HTML;
            }
            echo <<<HTML
				<li class="nav-item"><a class="nav-link" href="?m=corpus&a=generate&id=0">corpus wordlist</a></li>
HTML;
        } else {
            echo <<<HTML
			  <li class="nav-item"><a class="nav-link" href="?m=corpus&a=browse&id={$urlId}">view text #{$textId}</a></li>
			  <li class="nav-item"><div class="nav-link active">searching text #{$textId}</div></li>
HTML;
            if ($user->getSuperuser()) {
                echo <<<HTML
			      <li class="nav-item"><a class="nav-link" href="?m=corpus&a=edit&id={$urlId}">edit text #{$textId}</a></li>
HTML;
            }
            echo <<<HTML
				  <li class="nav-item"><a class="nav-link" href="?m=corpus&a=generate&id={$urlId}">text #{$textId} wordlist</a></li>
HTML;
        }
        echo <<<HTML
		  </ul>
			<hr/>
HTML;
    }
}
