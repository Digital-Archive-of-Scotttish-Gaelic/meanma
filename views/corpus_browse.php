<?php

namespace views;

use models;

class corpus_browse
{
	private $_model;   // an instance of models\corpus_browse
	private $_ms;   // an instance of models\manuscript

	public function __construct($model) {
		$this->_model = $model;
	}

	public function show($action = null) {
		if ($this->_model->getType() == "ms") {
			$this->_ms = models\manuscripts::getMSById($this->_model->getId());
		}
		if ($action == "edit") {
			$this->_writeEditForm();
			return;
		}
		$isCorpusIndex = $this->_model->getId() === '0';
		$wordId = $_GET['wid'] ?? '';
		if (!$isCorpusIndex && $wordId !== '') {
			$wordId = models\xmlfilehandler::validateWordId($wordId);
		}
		$textOutput = $isCorpusIndex ? null : $this->_model->getTransformedText();
		$user = models\users::getUser($_SESSION["user"]);
		$urlId = rawurlencode($this->_model->getId());
		$textId = models\security::escape($this->_model->getId());
		echo <<<HTML
		<ul class="nav nav-pills nav-justified" style="padding-bottom: 20px;">
HTML;
		if ($this->_model->getId()=="0") {
			echo <<<HTML
			  <li class="nav-item"><div class="nav-link active">viewing corpus</div></li>
		    <li class="nav-item"><a class="nav-link" href="?m=corpus&a=xsearch&id=0">search corpus</a></li>
HTML;
			if ($user->getSuperuser() || $user->getEditor()) {
				echo <<<HTML
			    <li class="nav-item"><a class="nav-link" href="?m=corpus&a=edit&id=0">add text</a></li>
HTML;
			}
			echo <<<HTML
				<li class="nav-item"><a class="nav-link" href="?m=corpus&a=generate&id=0">corpus wordlist</a></li>
HTML;
		}
		else {
			echo <<<HTML
			<li class="nav-item"><div class="nav-link active">viewing text #{$textId}</div></li>
		  <li class="nav-item"><a class="nav-link" href="?m=corpus&a=xsearch&id={$urlId}">search text #{$textId}</a></li>
HTML;
			if ($user->getSuperuser() || $user->getEditor()) {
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
HTML;
		if ($isCorpusIndex) {
			$this->_showCorpus();
		}
		else {
			$this->_showText($textOutput, $wordId);
		}
		$this->_writeJavascript();
		if ($this->_ms) {   //a manuscript so generate the required code
			$this->_writeMSJavascript();
		}
		models\collection::writeSlipDiv();
	}

	private function _writeEditForm() {
		$csrfToken = models\security::escape(models\security::csrfToken('application'));
		$urlId = rawurlencode($this->_model->getId());
		$textId = models\security::escape($this->_model->getId());
		$user = models\users::getUser($_SESSION["user"]);
		if (!($user->getSuperuser() || $user->getEditor())) {
			$this->show();
			return;
		}
		echo <<<HTML
		<ul class="nav nav-pills nav-justified" style="padding-bottom: 20px;">
HTML;
		if ($this->_model->getId()=="0") {
			echo <<<HTML
				<li class="nav-item"><a class="nav-link" href="?m=corpus&a=browse&id=0">view corpus</a></li>
				<li class="nav-item"><a class="nav-link" href="?m=corpus&a=xsearch&id=0">search corpus</a></li>
				<li class="nav-item"><div class="nav-link active">adding text</div></li>
				<li class="nav-item"><a class="nav-link" href="?m=corpus&a=generate&id=0">corpus wordlist</a></li>
HTML;
		}
		else {
			echo <<<HTML
				  <li class="nav-item"><a class="nav-link" href="?m=corpus&a=browse&id={$urlId}">view text #{$textId}</a></li>
				  <li class="nav-item"><a class="nav-link" href="?m=corpus&a=xsearch&id={$urlId}">search text #{$textId}</a></li>
				  <li class="nav-item"><div class="nav-link active">editing text #{$textId}</div></li>
					<li class="nav-item"><a class="nav-link" href="?m=corpus&a=generate&id={$urlId}">text #{$textId} wordlist</a></li>
HTML;
		}
		echo <<<HTML
		</ul>
		<hr/>
HTML;

		if ($this->_model->getID() == "0") {
			$formHtml = $this->_getFormSubTextSectionHtml();
		} else {
			$formHtml = $this->_getFormMetadataSectionHtml() . $this->_getFormFilepathSectionHtml();
		}
		echo <<<HTML
			<form id="corpusEdit" action="index.php?m=corpus&a=save&id={$urlId}" method="post">
				<input type="hidden" name="_csrf" value="{$csrfToken}">
				{$formHtml}
				<button type="submit" class="btn btn-primary">save</button>
				<a href="?m=corpus&a=browse&id={$urlId}"><button type="button" class="btn btn-secondary">cancel</button></a>

			</form>

		<!-- check to see if a user tries to leave the page without saving changes -->
		<script>
			let formChanged = false;
			let corpusEdit = document.getElementById('corpusEdit');
			corpusEdit.addEventListener('change', () => formChanged = true);
			window.addEventListener('beforeunload', (event) => {
        if (formChanged) {
          event.returnValue = 'You have unsaved changes!';
        }
			});
		</script>
HTML;
		if ($this->_model->canCreateChild()) {
			echo <<<HTML
				<hr>
				<h3>Add child text</h3>
				<form action="index.php?m=corpus&a=save&id={$urlId}" method="post">
					<input type="hidden" name="_csrf" value="{$csrfToken}">
					{$this->_getFormSubTextSectionHtml(true)}
					<button type="submit" class="btn btn-primary">Add child text</button>
				</form>
HTML;
		}
	}

	private function _getFormMetadataSectionHtml() {
		$textId = models\security::escape($this->_model->getId());
		$writersHtml = $this->_getWritersFormHtml();
		$title = models\security::escape($this->_model->getTitle());
		$shortTitle = models\security::escape($this->_model->getShortTitle());
		$author = models\security::escape($this->_model->getAuthor());
		$date = models\security::escape($this->_model->getDate());
		$displayDate = models\security::escape($this->_model->getDisplayDate());
		$publicationDate = models\security::escape($this->_model->getPublicationDate());
		$reference = models\security::escape($this->_model->getReferenceTemplate());
		$notes = models\security::escape($this->_model->getNotes());
		$levelHtml = <<<HTML
			<select name="textLevel" id="textLevel" class="form-control col-sm-4">
HTML;
		for ($i=0; $i<4; $i++) {
			$selected = $this->_model->getLevel() == $i ? "selected" : "";
			$levelHtml .= <<<HTML
				<option value="{$i}" {$selected}>{$i}</option>
HTML;
		}
		$levelHtml .= "</select>";
		$html = <<<HTML
					<div class="form-group row">
						<label class="col-sm-2 col-form-label" for="textId">Text ID :</label>
						<input class="form-control col-sm-4" disabled type="text" name="textId" id="textId" value="{$textId}">
					</div>
					<div class="form-group row">
						<label class="col-sm-2 col-form-label" for="textTitle">Title</label>
						<input class="form-control col-sm-4" type="text" name="textTitle" id="textTitle" value="{$title}" required>
					</div>
					<div class="form-group row">
						<label class="col-sm-2 col-form-label" for="textShortTitle">Short title</label>
						<input class="form-control col-sm-4" type="text" name="textShortTitle" id="textShortTitle" value="{$shortTitle}">
					</div>
					<div class="form-group row">
						<label class="col-sm-2 col-form-label" for="textAuthor">Author</label>
						<input class="form-control col-sm-4" type="text" name="textAuthor" id="textAuthor" value="{$author}">
					</div>
					<div>
						<h4>Writers</h4>
							{$writersHtml}
					</div>
					<div class="form-group row">
						<label class="col-sm-2 col-form-label" for="textDate">Internal Date</label>
						<input class="form-control col-sm-4" type="text" name="textDate" id="textDate" value="{$date}">
					</div>				
					<div class="form-group row">
						<label class="col-sm-2 col-form-label" for="textDisplayDate">Display Date</label>
						<input class="form-control col-sm-4" type="text" name="textDisplayDate" id="textDisplayDate" value="{$displayDate}">
					</div>
					<div class="form-group row">
						<label class="col-sm-2 col-form-label" for="textDate">Date of Publication</label>
						<input class="form-control col-sm-4" type="text" name="textPublicationDate" id="textPublicationDate" value="{$publicationDate}">
					</div>		
					<div class="form-group row">
						<label class="col-sm-2 col-form-label" for="textLevel">Text Level</label>
						{$levelHtml}
					</div>
					<div class="form-group row">
						<label class="col-sm-2 col-form-label" for="textDate">Reference Template</label>
						<textarea id="referenceTemplate" name="textReferenceTemplate">{$reference}</textarea>
						<script>
	            CKEDITOR.replace('referenceTemplate', {
	              contentsCss: 'https://dasg.ac.uk/meanma/css/ckCSS.css',
	              customConfig: 'https://dasg.ac.uk/meanma/js/ckConfig.js',
	              stylesSet : 'my_styles'
	            });
	            //add the small caps option for author names
	            CKEDITOR.stylesSet.add( 'my_styles', [
	              { name: 'small caps', element: 'span', styles: { 'font-variant': 'small-caps' } } 
							]);
            </script>
					</div>
					<div class="form-group row">
						<label class="col-sm-2 col-form-label" for="textNotes">Text Notes</label>
						<textarea class="form-control col-sm-4" id="textNotes" name="textNotes" rows="10">{$notes}</textarea>
					</div>
HTML;
		return $html;
	}

	private function _getFormSubTextSectionHtml(bool $child = false) {
		$idLabel = $child ? 'Child ID suffix' : 'Text ID';
		$prefix = $child ? models\security::escape($this->_model->getId()) . '-' : '';
		$html = <<<HTML
			<div class="form-group row">
				<label class="col-sm-2 col-form-label" for="subTextId">{$idLabel}</label>
				{$prefix}<input class="form-control col-sm-4" type="text" name="subTextId" id="subTextId"
					pattern="[1-9][0-9]*" inputmode="numeric" required>
			</div>
			<div class="form-group row">
				<label class="col-sm-2 col-form-label" for="subTextTitle">Title</label>
				<input class="form-control col-sm-4" type="text" name="subTextTitle" id="subTextTitle" required>
			</div>
HTML;
		if (!$child) {
			return $html;
		}
		foreach ([
			'ShortTitle' => 'Short title', 'Author' => 'Author', 'Date' => 'Internal date',
			'DisplayDate' => 'Display date', 'PublicationDate' => 'Publication date',
			'Filepath' => 'XML filepath', 'WriterId' => 'Writer ID',
		] as $field => $label) {
			$html .= <<<HTML
				<div class="form-group row">
					<label class="col-sm-2 col-form-label" for="subText{$field}">{$label}</label>
					<input class="form-control col-sm-4" type="text" name="subText{$field}" id="subText{$field}">
				</div>
HTML;
		}
		return $html . <<<HTML
			<div class="form-group row">
				<label class="col-sm-2 col-form-label" for="subTextLevel">Text level</label>
				<select name="subTextLevel" id="subTextLevel" class="form-control col-sm-4">
					<option value="0">Unrated</option>
					<option value="1">1</option>
					<option value="2">2</option>
					<option value="3">3</option>
				</select>
			</div>
			<div class="form-group row">
				<label class="col-sm-2 col-form-label" for="subTextReferenceTemplate">Reference template</label>
				<textarea class="form-control col-sm-4" name="subTextReferenceTemplate" id="subTextReferenceTemplate"></textarea>
			</div>
			<div class="form-group row">
				<label class="col-sm-2 col-form-label" for="subTextNotes">Notes</label>
				<textarea class="form-control col-sm-4" name="subTextNotes" id="subTextNotes"></textarea>
			</div>
HTML;
	}

	private function _getFormFilepathSectionHtml() {
		$filepath = models\security::escape($this->_model->getFilepath() ?? '');
		$html = <<<HTML
				<div class="form-group">
					<label for="filepath">Filepath</label>
					<input class="form-control" type="text" name="filepath" id="filepath" value="{$filepath}">
				</div>
HTML;
		return $html;
	}

	private function _showCorpus() {
		echo <<<HTML
			<table class="table">
				<tbody>
HTML;
		$texts = $this->_model->getTextList();
		foreach ($texts as $text) {
			$this->_writeRow($text);
		}
		echo <<<HTML
				</tbody>
			</table>
HTML;
	}

	private function _writeRow($text) {
//		$writerHtml = $this->_formatWriters($text);
		$urlId = rawurlencode((string)$text['id']);
		$textId = models\security::escape((string)$text['id']);
        $writerHtml = models\security::escape($text['author']);
		$title = models\security::escape($text['short_title'] ?: $text['title']);
		$volume = models\security::escape($text['reference_volume'] ?? '');
		$date = models\displaydate::html($text['date_display']);
		$levelColours = array(1 => "gold", 2 => "silver", 3 => "bronze");
		$levelHtml = $text["level"] == 0 ? "" : <<<HTML
			<i class="fas fa-star {$levelColours[$text["level"]]}"></i>
HTML;
		echo <<<HTML
      <tr>
        <td>#{$textId}</td>
        <td>{$levelHtml}</td>
        <td class="browseListTitle">
          <a href="?m=corpus&a=browse&id={$urlId}">{$title} {$volume}</a>
        </td>
        <td>{$writerHtml}</td>
        <td>{$date}</td>
      </tr>
HTML;
	}

/*	private function _formatWriters($text) {
		$writersInfo = $text["writers"];
		if (empty($writersInfo)) {
			return;
		}
		$writerList = [];
		foreach ($writersInfo as $writerInfo) {
			$nickname = (empty($writerInfo["nickname"])) ? "" : " (" . $writerInfo["nickname"] . ")";
			$writerList[] = <<<HTML
            <a href="?m=writers&a=browse&id={$writerInfo["writer_id"]}">
							{$writerInfo["forenames_en"]} {$writerInfo["surname_en"]}
						</a> {$nickname}
HTML;
		}
		return implode(", ", $writerList);
	}
*/
	/**
	 * Generates alist of existing writers and an input field for a new writer ID
	 * @return string $html
	 */
	private function _getWritersFormHtml() {
		return $this->_getWriterLinks() . <<<HTML
			<div class="form-group row">
				<label class="col-sm-2 col-form-label" for="writerId">Add writer by ID</label>
				<input class="form-control col-sm-4" type="text" name="writerId" id="writerId" inputmode="numeric">
			</div>
HTML;
	}

	private function _showText(?string $textOutput, string $wordId) {
		$wordId = models\security::escape($wordId);
		if ($textOutput === null && str_contains($this->_model->getId(), '-')) {
			$textOutput = '<p class="text-muted">No corpus XML file is configured for this text.</p>';
		}
		$rightPanelHtml = "";
		if ($this->_ms) {     // manuscript specific panels
			$textOutput = $this->_formatMS($textOutput);
			$rightPanelHtml = <<<HTML
				<ul class="nav nav-pills nav-justified" style="padding-bottom: 20px;">			
					<li class="nav-item"><a id="metaPanelSelect" class="link nav-link panel-link active">metadata</a></li>
					<li class="nav-item"><a id="wordPanelSelect" class="link nav-link panel-link">word info</a></li>			    
				  <li class="nav-item"><a id="diploPanelSelect" class="link nav-link panel-link">diplomatic</a></li>			
				  <li class="nav-item"><a id="imagePanelSelect" class="link nav-link panel-link">image</a></li>		  
				 </ul>
				 
				 <div id="metaPanel" class="panel">
				  {$this->_getMetaTableHtml()}
				 </div>
				 <div id="wordPanel" class="panel"><< please select a word</div>
				 <div id="diploPanel" class="panel"></div>
				 <div id="imagePanel" class="panel"><< please select a page</div>
HTML;
		} else {  // panels for non-manuscript texts

			if ($this->_model->getChildTextsInfo()) { // supertext so don't use metadata panel
				echo <<<HTML
					{$this->_getMetaTableHtml()}
HTML;
			} else {  // child text so populate metadata panel and write word info and image panels
				$rightPanelHtml = <<<HTML
				<ul class="nav nav-pills nav-justified" style="padding-bottom: 20px;">			
					<li class="nav-item"><a id="metaPanelSelect" class="link nav-link panel-link active">metadata</a></li>	
					<li class="nav-item"><a id="wordPanelSelect" class="link nav-link panel-link">word info</a></li>	
				  <li class="nav-item"><a id="imagePanelSelect" class="link nav-link panel-link">image</a></li>		  
				 </ul>
				 
				 <div id="metaPanel" class="panel">
					{$this->_getMetaTableHtml()}
				 </div>
				 <div id="wordPanel" class="panel"><< please select a word</div>
				 <div id="imagePanel" class="panel"><< please select a page</div>	
HTML;
			}
		}
		echo <<<HTML
			<div class="row flex-fill" style="min-height: 0;">
			<div id="lhs" class="col-6 mh-100" style="overflow-y: scroll;" data-highlight-word="{$wordId}">
					{$textOutput}
				</div>  <!-- end LHS -->
				<div id="rhs" class="col-6 mh-100" style="overflow-y: scroll;"> <!-- RHS panel -->
					{$rightPanelHtml}
				</div>  <!-- end RHS -->
			</div>  <!-- end row -->
HTML;
	}

	private function _getMetaTableHtml() {
		$id = models\security::escape($this->_model->getId());
		$title = models\security::escape($this->_model->getTitle());
		$shortTitle = models\security::escape($this->_model->getShortTitle());
		$filepath = models\security::escape($this->_model->getFilepath());
		$html = <<<HTML
			<table class="table" id="meta" data-hi="{$id}">
				<tbody>
					<tr><td>title</td><td>{$title}</td></tr>
					<tr><td>short title</td><td>{$shortTitle}</td></tr>
					{$this->_getWritersHtml()}
					{$this->_getDateHtml()}
					{$this->_getLevelHtml()}
					{$this->_getReferenceTemplateHtml()}
					{$this->_getNotesHtml()}
					{$this->_getParentTextHtml()}
					<tr><td>XML filepath</td><td>{$filepath}</td></tr>
					{$this->_getChildTextsHtml()}
				</tbody>
			</table>
HTML;
		return $html;
	}

	/**
	 * Adds extra code required for the Manuscript view.
	 * @param $input the MS HTML
	 * @return string the formatted HTML
	 */
	private function _formatMS($input) {
		$output = <<<HTML
					<div>
	          <small><a href="#" onclick="$('.numbers').toggle();">[toggle numbers]</a></small>
	          <br>
					</div>
					{$input}		
HTML;
		return $output;
	}

	private function _getLevelHtml() {
		if (!$this->_model->getLevel()) {
			return "";
		}
		$levelColours = array(1 => "gold", 2 => "silver", 3 => "bronze");
		$level = $this->_model->getLevel();
		$levelHtml = <<<HTML
			<i class="fas fa-star {$levelColours[$level]}"></i>
HTML;
		return "<tr><td>level</td><td>{$levelHtml}</td></tr>";
	}

	private function _getReferenceTemplateHtml() {
		if (!$this->_model->getReferenceTemplate()) {
			return "";
		}
		$reference = models\security::escape($this->_model->getReferenceTemplate());
		return "<tr><td>reference template</td><td>{$reference}</td></tr>";
	}

	private function _getNotesHtml() {
		if (!$this->_model->getNotes()) {
			return "";
		}
		$notes = nl2br(models\security::escape($this->_model->getNotes()));
		return "<tr><td>notes</td><td>{$notes}</td></tr>";
	}


	private function _getDateHtml() {
		$date = models\security::escape($this->_model->getDate() ?? 'Undated');
		$display = models\displaydate::html($this->_model->getDisplayDate());
		$publication = models\security::escape($this->_model->getPublicationDate());
		return <<<HTML
			<tr><td>internal date</td><td>{$date}</td></tr>
			<tr><td>display date</td><td>{$display}</td></tr>
			<tr><td>publication date</td><td>{$publication}</td></tr>
HTML;
	}

	private function _getParentTextHtml() {
		$parentText = $this->_model->getParentText();
		$pid = $parentText->getId();
		if ($pid == "0") {
			return "";
		}
		$html = '<tr><td>parent text</td><td>';
		$html .= '<a href="?m=corpus&a=browse&id=' . rawurlencode($pid) . '">';
		$html .= models\security::escape($parentText->getTitle());
		$html .= '</a></td></tr>';
		return $html;
	}

	private function _getWritersHtml() {
		$author = models\security::escape($this->_model->getAuthor());
		$writers = $this->_getWriterLinks();
		return ($author === '' ? '' : "<tr><td>author</td><td>{$author}</td></tr>")
			. ($writers === '' ? '' : "<tr><td>writers</td><td>{$writers}</td></tr>");
	}

	private function _getWriterLinks(): string {
		$links = [];
		foreach ($this->_model->getWriters() as $writer) {
			$id = rawurlencode((string)$writer->getId());
			$name = trim($writer->getForenamesEN() . ' ' . $writer->getSurnameEN());
			$name = models\security::escape($name ?: ('Writer ' . $writer->getId()));
			$links[] = '<a href="?m=writers&a=browse&amp;id=' . $id . '">' . $name . '</a>';
		}
		return implode(', ', $links);
	}

	private function _getChildTextsHtml() {
		if (!count($this->_model->getChildTextsInfo())) {
			return "";
		} else {
			$levelColours = array(1 => "gold", 2 => "silver", 3 => "bronze");
			$html = '<tr><td>contents</td><td>';
			$html .= '<div class="list-group list-group-flush">';
			foreach ($this->_model->getChildTextsInfo() as $childId => $childInfo) {
				$html .= '<div class="list-group-item list-group-item-action">';
					$html .= '<i class="fas fa-star ' . ($levelColours[$childInfo["level"]] ?? '') . '"></i>' . ' #' .
						models\security::escape((string)$childId) .
						': <a href="?m=corpus&a=browse&id=' . rawurlencode((string)$childId) .'">' . models\security::escape($childInfo["title"]);
				$html .= '</a>';
				if (!empty($childInfo["writers"])) {
					foreach ($childInfo["writers"] as $surname) {
						$html .= " (" . models\security::escape($surname) . ")";
					}
				}
				$displayDate = $childInfo['dateDisplay'];
				$displayDate = $displayDate === null || $displayDate === '' ? $childInfo['date'] : $displayDate;
				if ($displayDate !== null) {
					$html .= ' (' . models\displaydate::html($displayDate) . ')';
				}
				$html .= "</div>";
			}
			$html .= '</div></td></tr>';
		}
		return $html;
	}

	private function _getMetadataLinkHtml() {
		$textId = rawurlencode($this->_model->getId());
		$html = <<<HTML
			<tr>
				<td colspan="2">
					<small><a href="https://dasg.ac.uk/corpus/textmeta.php?text={$textId}&uT=y" target="_blank">more</a></small>
				</td>
			</tr>
HTML;
		return $html;
	}

	private function _writeMSModal() {
		echo <<<HTML
        <div class="modal fade" id="chunkModal" tabindex="-1" role="dialog">
          <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
              <div class="modal-header">
                <h5 class="modal-title"></h5>
              </div>
              <div class="modal-body">
                <div id="xmlView" style="display:none;"></div>
                <div id="textView"></div>
              </div>
              <div class="modal-footer">
                <button type="button" id="panelView" class="viewSwitch btn btn-success" data-dismiss="modal">panel view</button>
                <button type="button" id="toggleXmlView" class="btn btn-primary" data-action="xml">xml view</button>
                <button type="button" class="btn btn-secondary" data-dismiss="modal">close</button>
              </div>
            </div>
          </div>
        </div>
HTML;
	}

	private function _writeJavascript() {
		$scansFilepath = json_encode(SCANS_FILEPATH, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        $xmlFilepath = json_encode($this->_model->getFilepath() ?? '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

		echo <<<HTML
    <script>

        // jump to selected word
        window.addEventListener('load', function () {
            const scroller = document.getElementById('lhs');
            const wid = scroller?.dataset.highlightWord;
            const word = wid ? scroller.querySelector('#' + CSS.escape(wid)) : null;
            if (!word) {
                return;
            }

            word.classList.add('hi');
            const top = word.offsetTop - scroller.offsetTop - (scroller.clientHeight / 2) + (word.offsetHeight / 2);
            scroller.scrollTop = top;
        });


      $(function () {

        $('[data-toggle="tooltip"]').tooltip();
        
        
        //populate the word panel on word click
        $('.word').on('click', function () {
          const id = this.id;
          const wordform = this.textContent;
          const pos = this.dataset.pos;
          const lemma = this.dataset.lemma;
         
          //create the slip link (either existing "view" or  new "add")
          var request = $.ajax({
            url: 'ajax.php',
            data: {action: 'getSlipLinkHtml', filename: {$xmlFilepath}, id, pos, lemma, wordform},
            dataType: "html"}
          );
          request.done(function(slipHtml) {
            const details = $('<ul>').append(
              $('<li>').text('lemma: ' + lemma),
              $('<li>').text('POS: ' + pos),
              $('<li>').html(slipHtml)
            );
            $('#wordPanel').empty().append($('<h1>').text(wordform), details);
            $('.panel').hide();
			      $('.panel-link').removeClass('active');
			      $('#wordPanelSelect').addClass('active');	
			      $('#wordPanel').show();
          });
        });
        
        $('#imagePanelSelect').on('click', function() {
			     $('.panel').hide();
			     $('.panel-link').removeClass('active');
			     $(this).addClass('active');	
			     $('#imagePanel').show();
				});
        
        $('#wordPanelSelect').on('click', function() {
			     $('.panel').hide();
			     $('.panel-link').removeClass('active');
			     $(this).addClass('active');	
			     $('#wordPanel').show();
				});
        
        $('#metaPanelSelect').on('click', function() {
			     $('.panel').hide();
			     $('.panel-link').removeClass('active');
			     $(this).addClass('active');	
			     $('#metaPanel').show();
				});
        
        $('.scanLink').on('click', function () {
          const src = {$scansFilepath} + this.dataset.pdf;
          $('#imagePanel').empty().append($('<embed>').attr({width: '100%', height: '100%', src}));
          $('.panel').hide();  
          $('#metaPanelSelect').removeClass('active');
					$('#imagePanelSelect').addClass('active');
					$('#imagePanel').show();
					
        });
        
        $('.externalLink').on('click', function () {
          const src = this.dataset.url;
          if (!/^https?:\\/\\//i.test(src)) return;
          $('#rhs').empty().append($('<img>').attr({id: 'pageImage', height: '100%', src}));
          $('#pageImage').zoomio({
            fadeduration: 500
          }); 
        });
      });
      
    </script>
HTML;
	}

	private function _writeMSJavascript() {
		echo <<<HTML
			<script>
				
				$(function() {
				   
				   $('.chunk').hover(
            function(){ $(this).css('text-decoration', 'underline'); },
            function(){ $(this).css('text-decoration', 'inherit'); }
           );
				   
				   $('#diploPanelSelect').on('click', function () {
				     $('.panel').hide();
				     $('#wordPanelSelect, #metaPanelSelect, #imagePanelSelect').removeClass('active');
				     $(this).addClass('active');				     
				     let id = '{$this->_ms->getId()}';
				     $.ajax({url: 'ajax.php?action=msGetEditionHtml&id='+id+'&mode=diplo',
				      action: "get", dataType: "html"
				     })
				     .done(function(html) {
				        $('#diploPanel').html(html);
				        $('#diploPanel').show();
				      });
				   });
				   
				   $('#wordPanelSelect').on('click', function() {
				     $('.panel').hide();
				     $('.panel-link').removeClass('active');
				     $(this).addClass('active');	
				     $('#wordPanel').show();
				   });
				   
				   $('#metaPanelSelect').on('click', function() {
				     $('.panel').hide();
				     $('.panel-link').removeClass('active');
				     $(this).addClass('active');	
				     $('#metaPanel').show();
				   });
				   
				   $('#imagePanelSelect').on('click', function() {
				     $('.panel').hide();
				     $('.panel-link').removeClass('active');
				     $(this).addClass('active');	
				     $('#imagePanel').show();
				   });
				   
				   $('.chunk').on('click', function () {
				     $('.hi').removeClass('hi');
				     $(this).addClass("hi");
				     let chunkId = $(this).attr('id');
				     let modal = $('#chunkModal');
				     $.ajax({
				      url: 'ajax.php?action=msPopulateModal&chunkId='+chunkId+'&id={$this->_ms->getId()}',
				      dataType: "json"
				     })
				     .done(function(data) {						       
				       let xml = '<pre>'+data.xml+'</pre>';
				       var html = getModalHtmlChunk(data, true);	       
				       html += '<ul>';
				       if (data.child) {
				         html += getChildChunkHtml(data.child, '');
				         html += '</ul>';
				       }		      
				       $('#wordPanel').html(html);  //add the html to the rhs panel
				       $('.panel-link').removeClass('active');
							 $('#wordPanelSelect').addClass('active');
							 $('.panel').hide();
				       $('#wordPanel').show();
				     });
				   });
				   
				   $(document).on('click', '#toggleXmlView', function () {
				     if ($(this).attr('data-action') == "xml") {
				       $(this).attr('data-action', 'text');
				       $(this).text('text view');
				       $('#textView').hide();
				       $('#xmlView').show();
				     } else {
				       $(this).attr('data-action', 'xml');
				       $(this).text('xml view');
				       $('#xmlView').hide();
				       $('#textView').show();
				     }
				   });
				   
				   //highlight abbreviations and ligatures
				   $(document).on('mouseover', '.mouseover', function() {
				     let id = $(this).attr('id');
			// ! leaving in the duplicate handling code just in case - will probably delete ... SB
			//	     let ids = glyphId.split('|');      //provides for duplicate glyphs  
			//	     ids.forEach((id) => {				      				       
				        $('.'+id).css('background-color', 'yellow');
				        $('#'+id).css('text-decoration','underline');
			//	     });
				   });
				  
				   //remove highlight from abbreviations and ligatures
				   $(document).on('mouseout', '.mouseover', function() {
				     let id = $(this).attr('id');
			// ! leaving in the duplicate handling code just in case - will probably delete ... SB
			//	     let ids = glyphId.split('|');      //provides for duplicate glyphs  
			//	     ids.forEach((id) => {			
				        $('.'+id).css('background-color', 'inherit');
				        $('#'+id).css('text-decoration','inherit');
			//	     });
				   });
				   
				   $('.page').click(function(e){
					    e.stopImmediatePropagation();   //prevents outer link (e.g. word across pages) from overriding this one
					    var html = '';
					    var url = $(this).attr('data-facs');
					    var regex = /^((http[s]?|ftp):\/)?\/?([^:\/\s]+)((\/\w+)*\/)([\w\-\.]+[^#?\s]+)(.*)?(#[\w\-]+)?$/
					    var urlElems = regex.exec(url);
					    if (urlElems[3] == 'cudl.lib.cam.ac.uk') {  //complex case: write the viewer code
					      var paramElems = urlElems[6].split('/');
					      var mssNo = paramElems[0];
					      var pageNo = paramElems[1];
					      html = "<div style='position: relative; width: 100%; padding-bottom: 80%;'>";
					      html += "<iframe type='text/html' width='600' height='410' style='position: absolute; width: 100%; height: 100%;'";
					      html += " src='https://cudl.lib.cam.ac.uk/embed/#item="+mssNo+"&page="+pageNo+"&hide-info=true'";
					      html += " frameborder='0' allowfullscreen='' onmousewheel=''></iframe></div>";
					      $('#imagePanel').html(html);
					    }
					    else {    //simple case: just stick the url in an image tag for image viewer */
					      html = '<img id="msImage" src="' + url + '">';
								$('#imagePanel').html(html);
								$('#msImage').zoomio({
                  fadeduration: 500
                });
					    }
					    $('.panel').hide();
					    $('#diploPanelSelect, #metaPanelSelect, #wordPanelSelect').removeClass('active');
							$('#imagePanelSelect').addClass('active');
					    $('#imagePanel').show();
            });
				});
		
				function getChildChunkHtml(child, html) {
				  $.each(child, function(i, elem) {
				    html += getModalHtmlChunk(elem);
				    if (elem.child) {
				      html = getChildChunkHtml(elem.child, html);
				    }    
				  });
				  return html;
				}
				
				function getModalHtmlChunk(chunk, isTopLevel = false) {
				  var html;
				  if (isTopLevel) {
				    html = '<h1>' + chunk.headword + '</h1>';
				    html += '<ul>';
				  } else {
				    html = '<li><strong>' + chunk.headword + '</strong></li>';
				    html += '<ul>';
				  }			 	  
				  if (chunk.language != undefined) {
				    var langs = {la: "Latin", grk: "Greek", sco: "Scots", hbo: "Ancient Hebrew", jpa: "Aramaic", 
				      en: "English", und: "Unknown"};
				    let langCode = chunk.language["@attributes"]["lang"];
				    html += '<li>language: ' + langs[langCode] + '</li>';    
				  }		  
				  //get the hand info
				  if (chunk.handShift != undefined) {
				    var hand = chunk.handShift;
			      var handHtml = getScribeHtml(hand);
			      if (hand.subhands) {				        
			        $.each(hand.subhands, function (i, subhand) {
								handHtml += getScribeHtml(subhand);
			        });
			      } 
				    html += '<li>scribe: ' + handHtml + '</li>'; 
				  }
				  if (chunk.abbrevs.glyphs != undefined && chunk.abbrevs.glyphs.length) { //ligatures and abbreviations
				    html += '<li>scribal abbreviations and ligatures –</li><ul>'
			//	    var glyphRefs = []; //used to track used glyphs to hancle duplicates
				    $.each(chunk.abbrevs.glyphs, function(i, abbr) {
			// ! leaving in the duplicate handling code just in case - will probably delete ... SB
			//	      let ref = abbr.g["@attributes"]["ref"];
			//	      if (glyphRefs.includes(ref)) {  //ignore duplicate glyphs
			//	        return true;
			//	      }
			//	      glyphRefs.push(ref);
				      let corresp = abbr.corresp ? abbr.corresp[0] : '';
				      html += '<li><a target="_blank" id="' + abbr.g["@attributes"]["id"] + '" class="mouseover" href="' + corresp + '">' + abbr.name[0] + '</a>: ';
				      html += abbr.note[0] + ' (' + abbr.cert[0] + ' certainty)</li>';
				    });
				    html += '</ul>';				    
				  }
				  if (chunk.partOfInsertion != undefined) {
				    let ins = chunk.partOfInsertion;
				    let handHtml = ins.hand.id != null ?   + getScribeHtml(ins.hand) + ', ' : '';
				    html += '<li>part of insertion –</li><ul>';
				    html += '<li>[' + ins.fullWord + '] (' + handHtml + ins.place[0] + ')</li></ul>';
				  }
				  if (chunk.supplied != undefined && chunk.supplied.length) {
				    html += '<li>supplied by editor –<ul>';
				    $.each(chunk.supplied, function(i, supp) {
				      html += '<li>[' + supp[0] + '] (' + supp["@attributes"]["resp"] + ')</li>';
				    });
				    html += '</ul>';
				  }
				  
				  if (chunk.externalSupplied != undefined && chunk.externalSupplied.length) {
				    html += '<li>supplied by editor ';
				    $.each(chunk.externalSupplied, function(i, supp) {
				      html += '(' + supp.resp[0] + ')</li>';
				    });
				  }
				  
				  if (chunk.insertions != undefined && chunk.insertions.length) {
				    html += '<li>insertions –</li><ul>';
				    $.each(chunk.insertions, function(i, insertion) {
				      let handHtml = insertion.hand.id != null ? getScribeHtml(insertion.hand) + ', ' : '';
				      html += '<li>[' + insertion.word + '] (' + handHtml;
				      html += insertion.data["@attributes"]["place"] + ') ';
				    });
				    html += '</ul>';
				  }
				  if (chunk.deletions != undefined && chunk.deletions.length) {
				    html += '<li>deletions –</li><ul>';
				    $.each(chunk.deletions, function(i, deletion) {
				      html += '<li>[' + deletion.data[0] + '] (' + getScribeHtml(deletion.hand) + ')';
				    });
				    html += '</ul>';
				  }
				  if (chunk.externalDeletions != undefined && chunk.externalDeletions.length) {
				    html += '<li>part of the following deletion –</li><ul>';
				    $.each(chunk.externalDeletions, function(i, deletion) {
				      html += '<li>[ ' + deletion.data + ' ] (' + getScribeHtml(deletion.hand) + ')';
				    });
				    html += '</ul>';
				  }
				  if (chunk.damaged != undefined && chunk.damaged.length) {
				    html += '<li>text supplied for lost writing surface –</li><ul>';
				    $.each(chunk.damaged, function(i, damage) {			      
				      let replacedText = damage[0] ? damage[0] : damage.g;
				      html += '<li>';
				      if (replacedText) {
				        html += '[' + replacedText + '] ';
				      }
				      html += '(' + damage["@attributes"]["resp"] + ', ';
				      html += damage["@attributes"]["cert"] + ' certainty)';
				    });
				    html += '</ul>';
				  }
				  if (chunk.gapDamaged != undefined) {
				    let gapAttrs = chunk.gapDamaged["@attributes"];
				    html += '<li>damage: ' + gapAttrs["quantity"] + ' ' +gapAttrs["unit"] + ' (' + gapAttrs["resp"] + ')</li>'; 
				  }
				  if (chunk.gapObscured != undefined) {
				    let gapAttrs = chunk.gapObscured["@attributes"];
				    html += '<li>obscured: ' + gapAttrs["quantity"] + ' ' +gapAttrs["unit"] + ' (' + gapAttrs["resp"] + ')</li>'; 
				  }
				  if (chunk.gapSurfaceLost != undefined) {
				    let gapAttrs = chunk.gapSurfaceLost["@attributes"];
				    html += '<li>lost writing surface: ' + gapAttrs["quantity"] + ' ' +gapAttrs["unit"] + ' (' + gapAttrs["resp"] + ')</li>'; 
				  }
				  if (chunk.obscure != undefined && chunk.obscure.length) {
				    html += '<li>obscured sections –</li><ul>';
				    $.each(chunk.obscure, function(i, obscure) {
				      let replacedText = obscure.word ? obscure.word : obscure.g;
				      html += '<li>';
				      if (replacedText) {
				        html += '[' + replacedText + '] ';
				      }
				      html += '(' + obscure["@attributes"]["resp"] + ', ';
				      html += obscure["@attributes"]["cert"] + ' certainty)';
				    });
				    html += '</ul>';
				  }
				  if (chunk.externalEmendation) {
				    let emendation = chunk.externalEmendation;
				    html += '<li>editorial emendation – \'' + emendation.sic + '\' to \'';
				    html += emendation.corr + '\' (' + emendation.resp[0] + ')</li>';
				  }
				  if (chunk.emendation) {
				    html += '<li>editorial emendation – \'' + chunk.emendation.sic + '\' to \'';
				    html += chunk.emendation.corr + '\' (' + chunk.emendation.resp[0] + ')</li>';
				  }
				  if (chunk.interpObscureSection) {
				    html += '<li>part of a section whose interpretation is obscure</li>'
				  }
				  if (chunk.obscureSection) {
				    let section = chunk.obscureSection;
				    html += '<li>part of an obscured section ('+ section.resp[0] + ', ' + section.cert[0] + ' certainty)</li>';
				  }
				  if (chunk.pos) {
				    html += '<li>' + chunk.pos[0].replace('_', ' ') + '</li>';
				  }
				  if (chunk.edil) {
				    html += '<li>eDil: <a target="_blank" href="' + chunk.edil[0] + '">' + chunk.lemma[0] + '</a></li>';
				  }       
				  if (chunk.dwelly) {
				    html += '<li>Dwelly: <a target="_blank" href="' + chunk.dwelly["url"] + '">' + chunk.dwelly["hw"] + '</a></li>';
				  }
				  if (chunk.hdsg) {
				    html += '<li>HDSG: <a target="_blank" href="' + chunk.hdsg["url"][0] + '">' + chunk.hdsg["lemma"][0] + '</a></li>';
				  }
				  if (!chunk.edil && chunk.placeLemma) {
				    html += '<li>lemma: <a target="_blank" href="' + chunk.placeLemma[0] + '">' + chunk.lemma[0] + '</a></li>';
				  }
				  if (chunk.onomastics) {
				    html += '<li>' + chunk.onomastics.type; 
				    if (url = chunk.onomastics.url) {
				      html += ' (<a target="_blank" href="' + url[0] + '">info</a>)';
				    }
				    html += '</li>';
				  }
				  if (chunk.punctuation) {
				    html += '<li>is a character string';
				  }
				  var complexText = chunk.complexFlag ? 'syntactically complex –' : 'syntactically simple';
				  if (chunk.complexFlag == -1) {
				    complexText = '';
				  }
				  if (complexText) {
				    html += '<li>' + complexText + '</li>';
				  }
				  if (chunk.complexFlag > 0) {
				    html += '<ul>';
				  }
				  if (chunk.slipLinkHtml && !chunk.complexFlag) {
				    html += chunk.slipLinkHtml;
				  }
				  html += '</ul>';
				  //html += chunk.xml;
				  return html;		    
				}
				
				function getScribeHtml(hand) {
				  var writerId = hand.writerId != undefined ? hand.writerId[0] : 0; //hack until all MSS writers added to DB
				  var html = '';
				  var handHtml = '';
				  if (hand.forename[0] != undefined) {
				      handHtml += hand.forename[0] + ' ';
				    }
				    if (hand.surname) {
				      handHtml += hand.surname[0] == undefined ? 'Anonymous (' + hand.id[0] + ')' : hand.surname[0];
				    }
				  html += '<a href="?m=writers&a=browse&id=' + writerId + '" target="_blank">' + handHtml + '</a>'; 
				  return html;
				}
				
			</script>
HTML;
	}
}
