xquery version "3.1";

(: Force RESTXQ re-registration in Elemental :)

(:~
 : Meanma REST API for The Digital Archive of Scottish Gaelic.
 :
 : An implementation of https://app.swaggerhub.com/apis/evolvedbinary/meanma/1.0.0
 : in XQuery and RESTXQ for eXist-db.
 : 
 : @author Adam Retter <adam@evolvedbinary.com>
 : @owner Stephen Barrett <stephen.barrett@glasgow.ac.uk>
 :)
module namespace ma = "http://dasg.ac.uk/meanma/api";

import module namespace hsc = "https://tools.ietf.org/html/rfc2616#section-10" at "http-status-codes.xqm";

declare namespace c = "https://dasg.ac.uk/corpus/";
declare namespace http = "http://expath.org/ns/http-client";
declare namespace output = "http://www.w3.org/2010/xslt-xquery-serialization";
declare namespace range = "http://exist-db.org/xquery/range";
declare namespace rest = "http://exquery.org/ns/restxq";
declare namespace util = "http://exist-db.org/xquery/util";
declare namespace ft = "http://exist-db.org/xquery/lucene";

(:~
 : Configuration setting for the path to the database
 : collection in which to find the Meanma documents.
 :)
declare %private variable $ma:api-version as xs:string := "1.4.0";
declare %private variable $ma:data-collection-path as xs:string := "/db/apps/meanma";
declare %private variable $ma:default-context-size as xs:integer := 7;

(:~
 : Get the API version and return an XML representation.
 :
 : @return the version as XML
 :)
declare
    %rest:GET
    %rest:path("/version")
    %rest:produces("application/xml")
    %output:method("xml")
function ma:get-version-xml() {
  ma:get-version()
};

(:~
 : Get the API version and return a JSON representation.
 :
 : @return the version as JSON
 :)
declare
    %rest:GET
    %rest:path("/version")
    %rest:produces("application/json")
    %output:method("json")
function ma:get-version-json() {
  ma:get-version()
};

(:~
 : Return the API version.
 :
 : @return the API version.
 :)
declare
    %private
function ma:get-version() as element(version) {
    <version>{$ma:api-version}</version>
};


(:~
 : Returns lemma frequencies, optionally filtered by POS
 : and frequency range, with ordering and pagination.
 :)
declare
    %rest:GET
    %rest:path("/frequency/lemma")
    %rest:query-param("min", "{$min}")
    %rest:query-param("max", "{$max}")
    %rest:query-param("pos", "{$pos}")
    %rest:query-param("start", "{$start}")
    %rest:query-param("limit", "{$limit}")
    %rest:query-param("order", "{$order}")
    %rest:produces("application/xml")
function ma:frequency-lemma(
    $min as xs:string*,
    $max as xs:string*,
    $pos as xs:string*,
    $start as xs:string*,
    $limit as xs:string*,
    $order as xs:string*
) as element(frequency-results) {

    let $frequencies :=
        doc("/db/apps/meanma/data/frequencies.xml")/frequencies

    let $min-value :=
        if ($min[1] castable as xs:integer)
        then max((1, xs:integer($min[1])))
        else 1

    let $max-value :=
        if ($max[1] castable as xs:integer)
        then xs:integer($max[1])
        else ()

    let $pos-value :=
        normalize-space(string($pos[1]))

    let $start-value :=
        if ($start[1] castable as xs:integer)
        then max((1, xs:integer($start[1])))
        else 1

    let $limit-value :=
        if ($limit[1] castable as xs:integer)
        then max((1, min((500, xs:integer($limit[1])))))
        else 50

    let $order-value :=
        if (lower-case(string($order[1])) = "asc")
        then "asc"
        else "desc"

    let $matches :=
        for $lemma in $frequencies/lemma

        let $frequency :=
            if ($pos-value ne "")
            then
                let $pos-entry :=
                    $lemma/pos[@value eq $pos-value]
                return
                    if (exists($pos-entry))
                    then xs:integer($pos-entry/@count)
                    else 0
            else
                xs:integer($lemma/@total)

        where
            $frequency ge $min-value
            and (
                empty($max-value)
                or $frequency le $max-value
            )

        return
            <frequency-entry
                lemma="{string($lemma/@value)}"
                frequency="{$frequency}"
            />

    let $sorted :=
        if ($order-value = "asc")
        then
            for $entry in $matches
            order by
                xs:integer($entry/@frequency) ascending,
                lower-case(string($entry/@lemma)) ascending
            return $entry
        else
            for $entry in $matches
            order by
                xs:integer($entry/@frequency) descending,
                lower-case(string($entry/@lemma)) ascending
            return $entry

    let $total := count($sorted)

    let $page :=
        subsequence(
            $sorted,
            $start-value,
            $limit-value
        )

    return
        <frequency-results
            generated="{string($frequencies/@generated)}"
            total="{$total}"
            start="{$start-value}"
            limit="{$limit-value}"
            order="{$order-value}"
            min="{$min-value}">
        {
            if (exists($max-value))
            then attribute max {$max-value}
            else (),

            if ($pos-value ne "")
            then attribute pos {$pos-value}
            else (),

            for $entry in $page
            return
                <entry
                    lemma="{string($entry/@lemma)}"
                    frequency="{string($entry/@frequency)}"
                />
        }
        </frequency-results>
};

(:~
 : Returns word-form frequencies, optionally filtered by POS
 : and frequency range, with ordering and pagination.
 :
 : Word forms are case-insensitive because they were normalised
 : to lowercase when frequencies.xml was generated.
 :)
declare
    %rest:GET
    %rest:path("/frequency/word-form")
    %rest:query-param("min", "{$min}")
    %rest:query-param("max", "{$max}")
    %rest:query-param("pos", "{$pos}")
    %rest:query-param("start", "{$start}")
    %rest:query-param("limit", "{$limit}")
    %rest:query-param("order", "{$order}")
    %rest:produces("application/xml")
function ma:frequency-word-form(
    $min as xs:string*,
    $max as xs:string*,
    $pos as xs:string*,
    $start as xs:string*,
    $limit as xs:string*,
    $order as xs:string*
) as element(frequency-results) {

    let $frequencies :=
        doc("/db/apps/meanma/data/frequencies.xml")/frequencies

    let $min-value :=
        if ($min[1] castable as xs:integer)
        then max((1, xs:integer($min[1])))
        else 1

    let $max-value :=
        if ($max[1] castable as xs:integer)
        then xs:integer($max[1])
        else ()

    let $pos-value :=
        normalize-space(string($pos[1]))

    let $start-value :=
        if ($start[1] castable as xs:integer)
        then max((1, xs:integer($start[1])))
        else 1

    let $limit-value :=
        if ($limit[1] castable as xs:integer)
        then max((1, min((500, xs:integer($limit[1])))))
        else 50

    let $order-value :=
        if (lower-case(string($order[1])) = "asc")
        then "asc"
        else "desc"

    let $matches :=
        for $word-form in $frequencies/word-forms/word-form

        let $frequency :=
            if ($pos-value ne "")
            then
                let $pos-entry :=
                    $word-form/pos[@value eq $pos-value]
                return
                    if (exists($pos-entry))
                    then xs:integer($pos-entry/@count)
                    else 0
            else
                xs:integer($word-form/@total)

        where
            $frequency ge $min-value
            and (
                empty($max-value)
                or $frequency le $max-value
            )

        return
            <frequency-entry
                word-form="{string($word-form/@value)}"
                frequency="{$frequency}"
            />

    let $sorted :=
        if ($order-value = "asc")
        then
            for $entry in $matches
            order by
                xs:integer($entry/@frequency) ascending,
                lower-case(string($entry/@word-form)) ascending
            return $entry
        else
            for $entry in $matches
            order by
                xs:integer($entry/@frequency) descending,
                lower-case(string($entry/@word-form)) ascending
            return $entry

    let $total := count($sorted)

    let $page :=
        subsequence(
            $sorted,
            $start-value,
            $limit-value
        )

    return
        <frequency-results
            type="word-form"
            generated="{string($frequencies/@generated)}"
            total="{$total}"
            start="{$start-value}"
            limit="{$limit-value}"
            order="{$order-value}"
            min="{$min-value}">
        {
            if (exists($max-value))
            then attribute max {$max-value}
            else (),

            if ($pos-value ne "")
            then attribute pos {$pos-value}
            else (),

            for $entry in $page
            return
                <entry
                    word-form="{string($entry/@word-form)}"
                    frequency="{string($entry/@frequency)}"
                />
        }
        </frequency-results>
};


(:~
 : Returns a lightweight list of text IDs available in the corpus.
 :)
declare
    %rest:GET
    %rest:path("/text")
    %rest:produces("application/xml")
function ma:list-texts() as element(texts) {

    let $texts := collection($ma:data-collection-path)//c:text[@ref]

    return
        <texts count="{count($texts)}">
        {
            for $text in $texts
            let $ref := string($text/@ref)
            order by $ref
            return
                <text id="{$ref}"/>
        }
        </texts>
};

(:~
 : Get a Text by its ID and return an XML representation.
 :
 : @param $text-id the id of the Text
 :
 : @return the Text as XML, or an HTTP 404 response
 :)
declare
    %rest:GET
    %rest:path("/text/{$text-id}")
    %rest:produces("application/xml")
    %output:method("xml")
function ma:get-text-xml($text-id as xs:string) {
  ma:get-text($text-id)
};

(:~
 : Get a Text by its ID and return a JSON representation.
 :
 : @param $text-id the id of the Text
 :
 : @return the Text as JSON, or an HTTP 404 response
 :)
declare
    %rest:GET
    %rest:path("/text/{$text-id}")
    %rest:produces("application/json")
    %output:method("json")
function ma:get-text-json($text-id as xs:string) {
  ma:get-text($text-id)
};

declare
    %private
function ma:get-text($text-id as xs:string) {
  let $text as element(c:text)? := fn:collection($ma:data-collection-path)//c:text[@ref eq $text-id] (: NOTE(AR) SB confirmed that each text has a unique id :)
  return
    if (fn:exists($text))
    then
      $text
    else
      <rest:response>
        <http:response status="{$hsc:not-found}" message="Text Not Found"/>
      </rest:response>
};

(:~
 : Get a Word by its ID and return an XML representation.
 : 
 : @param word-id the id of the Word
 :
 : @return the Word as XML, or an HTTP 404 response
 :)
declare 
    %rest:GET
    %rest:path("/word/{$word-id}")
    %rest:produces("application/xml")
    %output:method("xml")
function ma:get-word-xml($word-id as xs:string) {
  ma:get-word($word-id)
};

(:~
 : Get a Word by its ID and return a JSON representation.
 :
 : @param $word-id the id of the Word
 :
 : @return the Word as JSON, or an HTTP 404 response
 :)
declare 
    %rest:GET
    %rest:path("/word/{$word-id}")
    %rest:produces("application/json")
    %output:method("json")
function ma:get-word-json($word-id as xs:string) {
  ma:get-word($word-id)
};

declare 
    %private
function ma:get-word($word-id as xs:string) {
  let $word as element(c:w)? := fn:collection($ma:data-collection-path)//c:w[@wid eq $word-id] (: NOTE(AR) SB confirms that each word should have a unique id :)
  return
    if (fn:exists($word))
    then
      $word
    else
      <rest:response>
        <http:response status="{$hsc:not-found}" message="Word Not Found"/>
      </rest:response>
};

(:~
 : Update a Word by its ID.
 :
 : @param $word-id the id of the Word
 : @param $word the new Word definition as XML
 :
 : @return An HTTP 201 or 400 response
 :)
declare
    %rest:PUT("{$word}")
    %rest:path("/word/{$word-id}")
    %rest:consumes("application/xml")
    %output:method("xml")
function ma:put-word-xml($word-id as xs:string, $word as document-node(element(c:w))) {
  ma:put-word($word-id, $word)
};

(:~
 : Update a Word by its ID.
 :
 : @param $word-id the id of the Word
 : @param $word-json the new Word definition as JSON
 :
 : @return An HTTP 201 or 400 response
 :)
declare
    %rest:PUT("{$word-json}")
    %rest:path("/word/{$word-id}")
    %rest:consumes("application/json")
    %output:method("json")
function ma:put-word-json($word-id as xs:string, $word-json) {
  ma:put-word($word-id, $word-json)
};

declare
    %private
function ma:put-word($word-id as xs:string, $word) {
  (: Convert the input $word into an XML document :)
  let $word as document-node(element(c:w))? :=
      if ($word instance of document-node(element(c:w)))
      then
        $word
      else if ($word instance of xs:string)
      then
        ma:word-text-json-to-word-xml($word)
      else if ($word instance of map(*) and fn:exists($word?wid))
      then
        ma:word-map-to-word-xml($word)
      else if ($word instance of xs:base64Binary)
      then
        ma:word-b64-json-to-word-xml($word)
      else()
  return
    
    (: Replace an existing Word :)
    if (fn:exists($word))
    then
        let $existing-word := fn:collection($ma:data-collection-path)//c:w[@wid eq $word-id]
        return
          if (fn:exists($existing-word))
          then
            let $word-doc-path := fn:document-uri(fn:root($existing-word))
            let $_ := update replace $existing-word with $word
            return
              (
                <rest:response>
                  <http:response status="{$hsc:created}"/>
                </rest:response>
                ,
                <updated uri="{$word-doc-path}">{$word}</updated>
              )
          else
            (: No existing word, let the caller know that they made a Bad Request :)
            (: NOTE(AR) SB confirmed that we should only be able to update existing words, we do not insert new words :)
            (
                <rest:response>
                  <http:response status="{$hsc:bad-request}"/>
                </rest:response>,
                ma:error-doc("MERR02", "No such existing word")
            )
    else
      (: Unable to extract the new Word from the request body, let the caller know that they made a bad request :)
      (
          <rest:response>
            <http:response status="{$hsc:bad-request}"/>
          </rest:response>,
          ma:error-doc("MERR03", "Word was not provided in the request body")
      )
};

declare
    %private
function ma:word-b64-json-to-word-xml($word-json as xs:base64Binary) as document-node(element(c:w)) {
  let $json-string := util:base64-decode($word-json cast as xs:string)
  return
    ma:word-text-json-to-word-xml($json-string)
};

declare
    %private
function ma:word-text-json-to-word-xml($word-json as xs:string) as document-node(element(c:w)) {
  let $json := fn:parse-json($word-json)
  return
    ma:word-map-to-word-xml($json)
};

declare
    %private
function ma:word-map-to-word-xml($word as map(*)) as document-node(element(c:w)) {
  document {
    element c:w {
      attribute wid { $json?wid },
      attribute id { $json?id },
      $json?pos ! attribute pos { . },
      $json?lemma ! attribute lemma { . },
      text { $json("#text") }
    }
  }
};

declare
    %rest:GET
    %rest:path("/word")
    %rest:query-param("word-form", "{$word-form}")
    %rest:query-param("head-form", "{$head-form}")
    %rest:query-param("pos", "{$pos}")
    %rest:query-param("text", "{$text}")
    %rest:query-param("context", "{$context}", "7")
    %rest:query-param("cross-line-groups", "{$cross-line-groups}", "true")
    %rest:query-param("experimental", "{$experimental}", "false")
    %rest:query-param("start", "{$start}", "1")
    %rest:query-param("limit", "{$limit}", "10")
    %rest:query-param("include-total", "{$include-total}", "false")
    %rest:query-param("order", "{$order}", "native")
    %rest:query-param("chronology", "{$chronology}")
    %rest:query-param("undated", "{$undated}")
    %rest:produces("application/xml")
    %output:method("xml")
function ma:search-word-xml(
    $word-form as xs:string*,
    $head-form as xs:string*,
    $pos as xs:string*,
    $text as xs:string*,
    $context as xs:string*,
    $cross-line-groups as xs:string*,
    $experimental as xs:string*,
    $start as xs:string*,
    $limit as xs:string*,
    $include-total as xs:string*,
    $order as xs:string*,
    $chronology as xs:string*,
    $undated as xs:string*
) {
    ma:search-word(
        $word-form,
        $head-form,
        $pos,
        $text,
        $context,
        lower-case($cross-line-groups[1]) eq "true",
        false(),
        lower-case($experimental[1]) eq "true",
        $start,
        $limit,
        lower-case($include-total[1]) eq "true",
        $order,
        $chronology,
        $undated
    )
};

declare
    %rest:GET
    %rest:path("/word")
    %rest:query-param("word-form", "{$word-form}")
    %rest:query-param("head-form", "{$head-form}")
    %rest:query-param("pos", "{$pos}")
    %rest:query-param("text", "{$text}")
    %rest:query-param("context", "{$context}", "7")
    %rest:query-param("cross-line-groups", "{$cross-line-groups}", "true")
    %rest:query-param("experimental", "{$experimental}", "false")
    %rest:query-param("start", "{$start}", "1")
    %rest:query-param("limit", "{$limit}", "10")
    %rest:query-param("include-total", "{$include-total}", "false")
    %rest:query-param("order", "{$order}", "native")
    %rest:query-param("chronology", "{$chronology}")
    %rest:query-param("undated", "{$undated}")
    %rest:produces("application/json")
    %output:method("json")
function ma:search-word-json(
    $word-form as xs:string*,
    $head-form as xs:string*,
    $pos as xs:string*,
    $text as xs:string*,
    $context as xs:string*,
    $cross-line-groups as xs:string*,
    $experimental as xs:string*,
    $start as xs:string*,
    $limit as xs:string*,
    $include-total as xs:string*,
    $order as xs:string*,
    $chronology as xs:string*,
    $undated as xs:string*
) {
    ma:search-word(
        $word-form,
        $head-form,
        $pos,
        $text,
        $context,
        lower-case($cross-line-groups[1]) eq "true",
        false(),
        lower-case($experimental[1]) eq "true",
        $start,
        $limit,
        lower-case($include-total[1]) eq "true",
        $order,
        $chronology,
        $undated
    )
};

(: Large projections can use the same search contract in an XML request body. :)
declare
    %rest:POST("{$body}")
    %rest:path("/word")
    %rest:consumes("application/xml")
    %rest:produces("application/json")
    %output:method("json")
function ma:search-word-post($body as document-node()) {
    let $request := $body/search
    return ma:search-word-json(
        $request/@word-form/string(), $request/@head-form/string(),
        $request/@pos/string(), $request/@text/string(), $request/@context/string(),
        ($request/@cross-line-groups/string(), "true")[1], $request/@experimental/string(),
        $request/@start/string(), $request/@limit/string(), $request/@include-total/string(),
        $request/@order/string(), $request/@chronology/string(), $request/@undated/string()
    )
};

declare
    %rest:HEAD
    %rest:path("/word")
    %rest:query-param("word-form", "{$word-form}")
    %rest:query-param("head-form", "{$head-form}")
    %rest:query-param("pos", "{$pos}")
    %rest:query-param("text", "{$text}")
    %rest:query-param("context", "{$context}", "7")
    %rest:query-param("cross-line-groups", "{$cross-line-groups}", "true")
    %rest:query-param("experimental", "{$experimental}", "false")
    %rest:query-param("start", "{$start}", "1")
    %rest:query-param("limit", "{$limit}", "10")
    %rest:query-param("include-total", "{$include-total}", "false")
    %rest:query-param("order", "{$order}", "native")
    %rest:query-param("chronology", "{$chronology}")
    %rest:query-param("undated", "{$undated}")
function ma:search-word-head(
    $word-form as xs:string*,
    $head-form as xs:string*,
    $pos as xs:string*,
    $text as xs:string*,
    $context as xs:string*,
    $cross-line-groups as xs:string*,
    $experimental as xs:string*,
    $start as xs:string*,
    $limit as xs:string*,
    $include-total as xs:string*,
    $order as xs:string*,
    $chronology as xs:string*,
    $undated as xs:string*
) {
    ma:search-word(
        $word-form,
        $head-form,
        $pos,
        $text,
        $context,
        lower-case($cross-line-groups[1]) eq "true",
        true(),
        lower-case($experimental[1]) eq "true",
        $start,
        $limit,
        lower-case($include-total[1]) eq "true",
        $order,
        $chronology,
        $undated
    )
};

(:~
 : Search for a word by its wordform and/or headform (lemma).
 :
 : @param $word-form search the 'w/text()' node - will be a matched against this and variants, see: @link ma:word-form-variants#1
 : @param $head-form search the 'w/@lemma' attribute - must be an exact match
 : @param $pos optional, restrict matches to one or more part-of-speech values
 : @param $text optional, one of more text ids that restrict the search to specific texts - filter on the `text/@ref` attribute
 : @param $context optional, either one number indicating the size of the context to return, or two numbers indicating the size of the pre-context and post-context to return. The context is the number of preceding and following words to return.
 : @param $cross-line-groups whether the pre and post context should cross line groups or remain in the line group of the $word
 : @param $head whether the request was a HEAD request, if true we only return a count of the results
 : @param $experimental whether to enable the experimental range:context lookup approach
 :)
declare
    %private
function ma:search-word(
    $word-form as xs:string?,
    $head-form as xs:string?,
    $pos as xs:string*,
    $text as xs:string*,
    $context as xs:string*,
    $cross-line-groups as xs:boolean,
    $head as xs:boolean,
    $experimental as xs:boolean,
    $start as xs:string*,
    $limit as xs:string*,
    $include-total as xs:boolean,
    $order as xs:string*,
    $chronology as xs:string*,
    $undated as xs:string*
) {  
  if (fn:empty($word-form) and fn:empty($head-form))
  then
    (: One of word-form or head-form must be specified, let the caller know that they made a Bad Request :)
    (
        <rest:response>
          <http:response status="{$hsc:bad-request}" message="word-form or head-form must be specified"/>
        </rest:response>,
        ma:error-doc("MERR01", "word-form or head-form must be specified")
    )
  
  else
    (: Process and refine the parameters :)
    
    let $start as xs:integer := max((1, (ma:safe-string-to-integer($start[1]), 1)[1]))

	let $limit as xs:integer :=
    	max((
        	1,
        	min((
            	100,
            	(ma:safe-string-to-integer($limit[1]), 10)[1]
        	))
    	))
    
    let $started := util:system-time()
    let $word-form as xs:string* := $word-form ! ma:word-form-variants(.)
    let $pos as xs:string* := ma:expand-comma-separated-values($pos)
    let $order-value as xs:string := lower-case(normalize-space(($order[1], "native")[1]))
    let $validation-error as xs:string? := ma:validate-search-order($order-value, $text, $chronology, $undated)
    let $text as xs:string* := ma:expand-comma-separated-values($text)
    let $context as xs:integer* := ma:expand-comma-separated-values($context) ! ma:safe-string-to-integer(.)
    let $pre-context as xs:integer := ($context[1], $ma:default-context-size)[1]
    let $post-context as xs:integer := ($context[2], $context[1], $ma:default-context-size)[1]
    let $chronology as xs:string* := ma:expand-comma-separated-values($chronology)
    let $undated as xs:string* := ma:expand-comma-separated-values($undated)
    let $finished-pre-processing := util:system-time() 
    return

    if (exists($validation-error))
    then
      (
        <rest:response>
          <http:response status="{$hsc:bad-request}" message="{$validation-error}"/>
        </rest:response>,
        ma:error-doc("MERR04", $validation-error)
      )
    else
    
    (: Search for the words :)
	let $all-matching-words :=
        let $ordered-matches :=
            if ($order-value eq "chronological")
            then ma:search-word-chronological($word-form, $head-form, $text, $chronology, $undated)
            else ma:search-word($word-form, $head-form, $text)
        return
            if (exists($pos))
            then filter($ordered-matches, function($word) { $word/@pos = $pos })
            else $ordered-matches

		(: Optionally obtain the exact total :)
		let $started-count := util:system-time()
		
		let $total :=
			if ($include-total)
			then count($all-matching-words)
			else ()
		
		let $finished-count := util:system-time()
		
		(: Take only the requested page :)
		let $matching-words :=
			fn:subsequence(
				$all-matching-words,
				$start,
				$limit
			)
		
		let $finished-search := util:system-time()

      return

        (: Add context only to the paginated matches :)
		let $matching-words-in-context :=
			$matching-words !
				<result text-ref="{ma:source-text-ref(.)}">{
					ma:add-word-context(
						.,
						$pre-context,
						$post-context,
						$cross-line-groups
					)
				}</result>
		
		let $finished-add-context := util:system-time()
		
		return
			ma:search-word-results(
				$head,
				$matching-words-in-context,
				$started,
				$finished-pre-processing,
				$started-count,
				$finished-count,
				$finished-search,
				$finished-add-context,
				$start,
				$limit,
				$total
			)
		};

(:~
 : Validates native or chronological search ordering.
 :)
declare
    %private
function ma:validate-search-order(
    $order as xs:string,
    $text as xs:string*,
    $chronology-values as xs:string*,
    $undated-values as xs:string*
) as xs:string? {
  let $chronology := ma:expand-comma-separated-values($chronology-values)
  let $undated := ma:expand-comma-separated-values($undated-values)
  return
  if (not($order = ("native", "chronological")))
  then concat("Unsupported search order: ", $order)
  else if (ma:invalid-text-list($text))
  then "text contains an invalid text identifier"
  else if ($order eq "chronological" and empty($chronology-values))
  then "chronological ordering requires a chronology projection"
  else if (
    $order eq "chronological"
    and ma:invalid-text-list($chronology-values)
  )
  then "chronology contains an invalid text identifier"
  else if (
    $order eq "chronological"
    and count(distinct-values($chronology)) ne count($chronology)
  )
  then "chronology contains duplicate text identifiers"
  else if (
    $order eq "chronological"
    and ma:invalid-text-list($undated-values)
  )
  then "undated contains an invalid text identifier"
  else if (
    $order eq "chronological"
    and count(distinct-values($undated)) ne count($undated)
  )
  then "undated contains duplicate text identifiers"
  else if ($order eq "chronological" and exists($undated[not(. = $chronology)]))
  then "undated contains an identifier outside the chronology projection"
  else ()
};

declare %private function ma:valid-text-ref($ref as xs:string) as xs:boolean {
  string-length($ref) le 51 and
    (matches($ref, "^_[1-9][0-9]*(-[1-9][0-9]*)?$") or exists(ma:legacy-chronology-parent($ref)))
};

declare %private function ma:invalid-text-list($values as xs:string*) as xs:boolean {
  some $value in $values satisfies
    (if ($value eq "") then count($values) gt 1
     else some $ref in tokenize($value, ",") satisfies not(ma:valid-text-ref(normalize-space($ref))))
};

(: Keep this compatibility list aligned with models/textidentifier.php. :)
declare %private function ma:legacy-chronology-parent($ref as xs:string) as xs:string? {
  if (matches($ref, "^_192-(0|[1-9]|1[012456789]|11a|2[012])$"))
  then "_192"
  else ()
};

declare %private function ma:source-text-ref($word as element(c:w)) as xs:string {
  string($word/ancestor::c:text[@ref][1]/@ref)
};

declare %private function ma:sort-text-refs($refs as xs:string*) as xs:string* {
  for $ref in $refs
  let $parts := tokenize(substring($ref, 2), "-")
  let $base := $parts[1]
  let $suffix := if (exists($parts[2])) then replace($parts[2], "[^0-9].*$", "") else ""
  order by not(ma:valid-text-ref($ref)), string-length($base), $base,
      string-length($suffix), $suffix, $ref
  return $ref
};

(: Resolve dates once per source. An explicit NULL row takes precedence over
 : a legacy parent association. Missing sources are merged into the NULL tail. :)
declare %private function ma:effective-chronology(
    $sources as xs:string*,
    $chronology as xs:string*,
    $undated as xs:string*
) as xs:string* {
  let $projected := map:merge($chronology ! map:entry(., true()))
  let $null-keys := map:merge($undated ! map:entry(., true()))
  let $groups := map:merge(
    for $source in distinct-values($sources)
    let $parent := ma:legacy-chronology-parent($source)
    let $key := if (map:contains($projected, $source)) then $source
      else if (exists($parent) and map:contains($projected, $parent)) then $parent
      else ""
    group by $key
    return map:entry($key, $source)
  )
  return (
    for $key in $chronology
    where not(map:contains($null-keys, $key))
    return ma:sort-text-refs($groups($key)),
    ma:sort-text-refs((map:get($groups, ""), $undated ! map:get($groups, .)))
  )
};

(:~
 : Searches documents in the MySQL chronology projection, preserving the
 : native occurrence order inside each corpus text.
 :)
declare
    %private
function ma:search-word-chronological(
    $word-form as xs:string?,
    $head-form as xs:string?,
    $text-filter as xs:string*,
    $projection as xs:string*,
    $undated as xs:string*
) as element(c:w)* {
  let $texts := fn:collection($ma:data-collection-path)//c:text[@ref]
  let $candidate-texts := if (exists($text-filter)) then $texts[@ref = $text-filter] else $texts
  let $chronology := ma:effective-chronology($candidate-texts/@ref/string(), $projection, $undated)
  for $batch-number in 1 to xs:integer(ceiling(count($chronology) div 50))
  let $batch := subsequence($chronology, (($batch-number - 1) * 50) + 1, 50)
  let $batch-ranks := map:merge(
    for $text-id at $position in $batch
    return map:entry($text-id, $position)
  )
  let $batch-texts := $candidate-texts[@ref = $batch]
  let $batch-matches := ma:search-word-in-text($word-form, $head-form, $batch-texts)
  return
    for $word in $batch-matches
    let $word-text-id := ma:source-text-ref($word)
    where map:contains($batch-ranks, $word-text-id)
    stable order by map:get($batch-ranks, $word-text-id)
    return $word
};

declare
    %private
function ma:search-word-in-text(
    $word-form as xs:string?,
    $head-form as xs:string?,
    $text as element(c:text)*
) as element(c:w)* {
  if (exists($word-form) and exists($head-form))
  then
    $text//c:w[
      @lemma eq $head-form
    ][
      ft:query(., $word-form)
    ]
  else if (exists($word-form))
  then
    $text//c:w[
      ft:query(., $word-form)
    ]
  else if (exists($head-form))
  then
    $text//c:w[@lemma eq $head-form]
  else ()
};

(:~
 : Formats the search-word results for sending back via RESTXQ.
 :
 : @param $head true to produce a response suitable for a HTTP GET request, false otherwise.
 : @param $results the results.
 : @param $started the time that the query started.
 : @param $finished-pre-processing the time that the pre-processing finished.
 : @param $finished-search the time that the search finished.
 : @param $finished-add-context the time that adding the context to the search results finished.
 :
 : @return a response suitable for sending back via RESTXQ.
 :)
declare
    %private
function ma:search-word-results(
    $head as xs:boolean,
    $results as element(result)*,
    $started as xs:time,
    $finished-pre-processing as xs:time,
    $started-count as xs:time,
    $finished-count as xs:time,
    $finished-search as xs:time,
    $finished-add-context as xs:time,
    $start as xs:integer,
    $limit as xs:integer,
    $total as xs:integer?
) {  if ($head)
  then
    <rest:response>
      <http:response status="{$hsc:ok}">
        <http:header name="X-Time-Pre-Processing" value="{ma:milliseconds-between($started, $finished-pre-processing)}"/>
        <http:header name="X-Time-Search" value="{ma:milliseconds-between($finished-pre-processing, $finished-search)}"/>
        <http:header name="X-Time-Add-Context" value="{ma:milliseconds-between($finished-search, $finished-add-context)}"/>
        <http:header name="X-Results-Count" value="{count($results)}"/>
      </http:response>
    </rest:response>
  else
    <results xmlns:c="https://dasg.ac.uk/corpus/"
		pre-processing-time="{ma:milliseconds-between($started, $finished-pre-processing)}"
		count-time="{ma:milliseconds-between($started-count, $finished-count)}"
		search-time="{ma:milliseconds-between($finished-count, $finished-search)}"
		add-context-time="{ma:milliseconds-between($finished-search, $finished-add-context)}"
		count="{count($results)}"
		start="{$start}"
		limit="{$limit}"
		>
		{
			if (exists($total))
			then attribute total { $total }
			else (),
			$results
		}
	</results>
};

(:~
 : Searches in the database for words that match the word-form, head-form, and/or text-id(s).
 :
 : @param $word-form search the 'w/text()' node - will be a matched against this and variants, see: @link ma:word-form-variants#1
 : @param $head-form search the 'w/@lemma' attribute - must be an exact match
 : @param $text optional, one of more text ids that restrict the search to specific texts - filter on the `text/@ref` attribute
 :
 : @return any matching word elements
 :)
declare
    %private
function ma:search-word($word-form as xs:string?, $head-form as xs:string?, $text-id as xs:string*) as element(c:w)* {
  if (exists($text-id))
  then
    let $texts := fn:collection($ma:data-collection-path)//c:text[@ref = $text-id]
    return filter(ma:search-word-in-text($word-form, $head-form, $texts),
        function($word) { ma:source-text-ref($word) = $text-id })
  else if (fn:exists($word-form) and fn:exists($head-form))
  then
    fn:collection($ma:data-collection-path)//c:w[@lemma eq $head-form][ft:query(., $word-form)]
  else if (fn:exists($word-form))
  then fn:collection($ma:data-collection-path)//c:w[ft:query(., $word-form)]
  else if (fn:exists($head-form))
  then fn:collection($ma:data-collection-path)//c:w[@lemma eq $head-form]
  else
    ()
};

(:~
 : Given a word-form, this function may return that word-form plus variants of it.
 :
 : @param $word-form the word form
 :
 : @return the word-form and any additonal variants thereof
 :)
declare
    %private
function ma:word-form-variants($word-form as xs:string) as xs:string+ {
  $word-form
  
  (: NOTE(AR)
   :
   : Stephen Barrett could use this to for example
   : return a variant where 'h' is the second variant of the word-form.
   :
   : e.g. `($word-form, fn:replace($word-form, "(.).+", "$1h$2"))
  :)
};

(:~
 : Takes a word and surrounds it with a pre and post context of words.
 :
 : As the words may transition line groups, we return the results
 : as a sequence of line groups. The matched word within
 : the result will be annotated with the `match="true"` attribute.
 :
 : @param $word the word to surround with context.
 : @param $pre-context-max-size the maximum pre context number of words to collect
 : @param $post-context-max-size the maximum post context number of words to collect
 : @param $cross-line-groups whether the pre and post context should cross line groups or remain in the line group of the $word
 :
 : @param A sequence of one of more line groups containing and surrounding the matched word.
 :)
declare
    %private
function ma:add-word-context($word as element(c:w), $pre-context-max-size as xs:integer, $post-context-max-size as xs:integer, $cross-line-groups as xs:boolean) as element(c:lg)+ {
  let $pre-context as element(c:lg)* :=  if ($cross-line-groups) then ma:collect-pre-context-across-lg($word, $pre-context-max-size)   else ma:collect-pre-context($word, $pre-context-max-size)
  let $post-context as element(c:lg)* := if ($cross-line-groups) then ma:collect-post-context-across-lg($word, $post-context-max-size) else ma:collect-post-context($word, $post-context-max-size)
  
  let $word-preamble :=
      if (fn:empty($word/preceding-sibling::c:w))
      then
        (: if the first word, include any preceding nodes before the word within the lg which are not themselves w :)
        $word/preceding-sibling::node()
      else()
      
  let $word-postamble :=
      if (fn:empty($word/following-sibling::c:w))
      then
        (: At the end of a structural container retain only trailing
           punctuation, never the arbitrary remainder of a long c:p. :)
        $word/following-sibling::c:pc
      else()

  let $word-with-match-annotation := ma:add-match-attribute($word)
  
  return
    (: join the lg together where necessary :)

    if ($pre-context[@includes-word eq "true"] and $post-context[@includes-word eq "true"])
    then
      (: matched word is in both pre and post context so join word with last lg of pre-context and first lg of post-context :)
      (
        $pre-context[position() ne last()],
        <c:lg>
        {
          $pre-context[last()]/child::node(),
          $word-preamble,
          $word-with-match-annotation,
          $word-postamble,
          $post-context[1]/child::node()          
        }
        </c:lg>,
        $post-context[position() gt 1]
      )

    else if ($pre-context[@includes-word eq "true"])
    then
      (: matched word is in pre-context so join word with last lg of pre-context :)
      (
        $pre-context[position() ne last()],
        <c:lg>
        {
          $pre-context[last()]/child::node(),
          $word-preamble,
          $word-with-match-annotation,
          $word-postamble
        }
        </c:lg>,
        $post-context
      )
    
    else if ($post-context[@includes-word eq "true"])
    then
      (: matched word is in post-context so join word with first lg of post-context :)
      (
        $pre-context,
        <c:lg>
        {
          $word-preamble,
          $word-with-match-annotation,
          $word-postamble,
          $post-context[1]/child::node()          
        }
        </c:lg>,
        $post-context[position() gt 1]
      )
    
    else
      (: no joining of lg required :)
      (
        $pre-context,
        <c:lg>
        {
          $word-preamble,
          $word-with-match-annotation,
          $word-postamble
        }
        </c:lg>,
        $post-context
      )
};

(:~
 : Collect `n` words before a matched word, i.e. the pre-context.
 : 
 : Will include all nodes between words, this will
 : NOT cross `lg` (line groups), if you want that
 : use ma:collect-pre-context-across-lg() instead.
 :
 : @param $word the word that was matched.
 : @param $pre-context-size the number of words to collect.
 :
 : @return zero of one lg elements containing nodes that appear before the
 :    provided $word. The lg element will be
 :    annotated with the includes-word="true" attribute.
 :)
declare
    %private
function ma:collect-pre-context($word as element(c:w)?, $pre-context-size as xs:integer) as element(c:lg)? {
  if (fn:empty($word) or $pre-context-size le 0)
  then
    ()
  else
    
    let $preceding-n-words := $word/preceding-sibling::c:w[fn:position() le $pre-context-size]
    let $first-preceding-n-word := $preceding-n-words[1]
    let $last-preceding-n-word := $preceding-n-words[last()]
    
    let $pre-context :=
      (
        $first-preceding-n-word
        ,
        $word/preceding-sibling::node()[. >> $first-preceding-n-word]
        ,
        if (fn:empty($last-preceding-n-word/preceding-sibling::c:w))
        then
          (: include any preceding nodes before the last w within an lg which are not themselves w :)
          $last-preceding-n-word/preceding-sibling::node()
        else()
      )

    return
        if (fn:exists($pre-context))
        then
          element c:lg {
            attribute includes-word { fn:true() },
            $pre-context
          }
        else
          ()
};

(:~
 : Collect `n` words before a matched word, i.e. the pre-context.
 : 
 : Will include all nodes between words, and will
 : cross structural containers (`p` or `lg`) to collect enough words.
 :
 : @param $word the word that was matched.
 : @param $pre-context-remaining the number of words to collect.
 :
 : @return zero of more n of lg elements containing nodes that appear before the
 :    provided $word. If the lg element contains the matched word it will be
 :    annotated with the includes-word="true" attribute.
 :)
declare
    %private
function ma:collect-pre-context-across-lg($word as element(c:w)?, $pre-context-remaining as xs:integer) as element(c:lg)* {
  if (fn:empty($word) or $pre-context-remaining le 0)
  then
    ()
  else
    
    let $preceding-n-words := $word/preceding-sibling::c:w[fn:position() le $pre-context-remaining]
    let $first-preceding-n-word := $preceding-n-words[1]
    let $last-preceding-n-word := $preceding-n-words[last()]
    
    let $pre-context :=
      (
        $first-preceding-n-word
        ,
        $word/preceding-sibling::node()[. >> $first-preceding-n-word]
        ,
        if (fn:empty($last-preceding-n-word/preceding-sibling::c:w))
        then
          (: include any preceding nodes before the last w within an lg which are not themselves w :)
          $last-preceding-n-word/preceding-sibling::node()
        else()
      )
    let $pre-context :=
        (: check if we need to move up a lg... :)
        if (fn:empty($pre-context) and $word/parent::c:lg[preceding-sibling::c:lg[c:w]])
        then
          (: Yes, find words in preceding lg :)
          let $preceding-lg-word := $word/parent::c:lg/preceding-sibling::c:lg[c:w][1]/c:w[fn:last()]
          let $preceding-lg-n-words := ($preceding-lg-word/preceding-sibling::c:w[fn:position() lt $pre-context-remaining], $preceding-lg-word)
          let $last-preceding-lg-n-word := fn:head($preceding-lg-n-words)
          return
          (
            $last-preceding-lg-n-word
            ,
            $preceding-lg-word/parent::c:lg/node()[. >> $last-preceding-lg-n-word]
          )              
        else
          (: No, use words in current lg :)
          $pre-context

    let $pre-context-words := $pre-context[node-name(.) eq xs:QName("c:w")]
    return
      (
        ma:collect-pre-context-across-lg(fn:head($pre-context-words), $pre-context-remaining - fn:count($pre-context-words))
        ,
        if (fn:exists($pre-context))
        then
          element c:lg {
            if ($pre-context[1]/parent::c:lg[c:w = $word])
            then
              attribute includes-word { fn:true() }
            else
              (),
            $pre-context
          }
        else
          ()
      )
};

(:~
 : Collect `n` words after a matched word, i.e. the post-context.
 : 
 : Will include all nodes between words, this will
 : NOT cross `lg` (line groups), if you want that
 : use ma:collect-post-context-across-lg() instead.
 :
 : @param $word the word that was matched.
 : @param $post-context-size the number of words to collect.
 :
 : @return zero of one lg elements containing nodes that appear after the
 :    provided $word. The lg element will be
 :    annotated with the includes-word="true" attribute.
 :)
declare
    %private
function ma:collect-post-context($word as element(c:w)?, $post-context-size as xs:integer) as element(c:lg)? {
  if (fn:empty($word) or $post-context-size le 0)
  then
    ()
  else
    
    let $following-n-words := $word/following-sibling::c:w[fn:position() le $post-context-size]
    let $last-following-n-word := $following-n-words[last()]

    (: Bound the post-context explicitly by sibling identity.  Using the
       document-order comparison (. << $last-following-n-word) here caused
       some long c:p elements to leak their entire remaining contents into
       the result.  Select only siblings from immediately after the match up
       to and including the Nth following c:w. :)
    let $post-context :=
      if (fn:exists($last-following-n-word))
      then
        $word/following-sibling::node()[
          . is $last-following-n-word
          or following-sibling::node()[. is $last-following-n-word]
        ]
      else
        ()

    return
      if (fn:exists($post-context))
      then
        element c:lg {
          attribute includes-word { fn:true() },
          $post-context
        }
      else
        ()
};

(:~
 : Collect `n` words after a matched word, i.e. the post-context.
 : 
 : Will include all nodes between words, and will
 : cross structural containers (`p` or `lg`) to collect enough words.
 :
 : @param $word the word that was matched.
 : @param $post-context-remaining the number of words to collect.
 :
 : @return zero of more n of lg elements containing nodes that appear after the
 :    provided $word. If the lg element contains the matched word it will be
 :    annotated with the includes-word="true" attribute.
 :)
declare
    %private
function ma:collect-post-context-across-lg($word as element(c:w)?, $post-context-remaining as xs:integer) as element(c:lg)* {
  if (fn:empty($word) or $post-context-remaining le 0)
  then
    ()
  else
    
    let $following-n-words := $word/following-sibling::c:w[fn:position() le $post-context-remaining]
    let $last-following-n-word := $following-n-words[last()]

    (: Bound the post-context explicitly by sibling identity.  Using the
       document-order comparison (. << $last-following-n-word) here caused
       some long c:p elements to leak their entire remaining contents into
       the result.  Select only siblings from immediately after the match up
       to and including the Nth following c:w. :)
    let $post-context :=
      if (fn:exists($last-following-n-word))
      then
        $word/following-sibling::node()[
          . is $last-following-n-word
          or following-sibling::node()[. is $last-following-n-word]
        ]
      else
        ()

    let $post-context :=
        (: If the current structural container has no following words,
           continue into the next sibling container of the same kind.  Most
           corpus prose is c:p; verse may use c:lg. :)
        if (fn:empty($post-context)
            and fn:exists(
              $word/parent::*[self::c:p or self::c:lg]
                /following-sibling::*[
                  node-name(.) eq node-name($word/parent::*)
                ][c:w][1]
            ))
        then
          let $next-container :=
            $word/parent::*[self::c:p or self::c:lg]
              /following-sibling::*[
                node-name(.) eq node-name($word/parent::*)
              ][c:w][1]
          let $last-following-container-word :=
            $next-container/c:w[position() le $post-context-remaining][last()]
          return
            if (fn:exists($last-following-container-word))
            then
              $next-container/node()[
                . is $last-following-container-word
                or following-sibling::node()[. is $last-following-container-word]
              ]
            else
              ()
        else
          $post-context

      let $post-context-words := $post-context[node-name(.) eq xs:QName("c:w")]
      return
        (
          if (fn:exists($post-context))
          then
            element c:lg {
              if ($post-context[1]/parent::*[self::c:p or self::c:lg][c:w = $word])
              then
                attribute includes-word { fn:true() }
              else
                (),
              $post-context
            }
          else
            ()
          ,
          ma:collect-post-context-across-lg($post-context-words[last()], $post-context-remaining - fn:count($post-context-words))
        )
};




(:
 : Return all forms for a lemma/head-form, grouped by surface word-form and POS.
 :
 : This is intended for dictionary-style views where the caller needs the
 : distinct forms for a lemma and the number/identity of occurrences of each
 : form, but does not need word context.
 :
 : Example:
 :   /xforms?head-form=bi
 :   /xforms?head-form=bi&text=123,456
 :
 : Each <form> represents the equivalent of the PHP wordform|pos grouping.
 : Optional include-texts summaries return distinct source references for each
 : group without serialising individual occurrences or generating context.
 :)

declare
  %rest:GET
  %rest:path("/xforms")
  %rest:query-param("head-form", "{$head-form}")
  %rest:query-param("text", "{$text}")
  %rest:produces("application/xml")
  %output:method("xml")
  %rest:query-param("include-texts", "{$include-texts}", "false")
function ma:search-xforms-xml($head-form as xs:string*, $text as xs:string*, $include-texts as xs:string*) {
  ma:search-xforms($head-form, $text, lower-case($include-texts[1]) eq "true")
};

declare
  %rest:GET
  %rest:path("/xforms")
  %rest:query-param("head-form", "{$head-form}")
  %rest:query-param("text", "{$text}")
  %rest:produces("application/json")
  %output:method("json")
  %rest:query-param("include-texts", "{$include-texts}", "false")
function ma:search-xforms-json($head-form as xs:string*, $text as xs:string*, $include-texts as xs:string*) {
  ma:search-xforms($head-form, $text, lower-case($include-texts[1]) eq "true")
};

declare
  %rest:POST("{$body}")
  %rest:path("/xforms")
  %rest:consumes("application/xml")
  %rest:produces("application/json")
  %output:method("json")
function ma:search-xforms-post($body as document-node()) {
  let $request := $body/search
  return ma:search-xforms-json($request/@head-form/string(), $request/@text/string(), $request/@include-texts/string())
};

declare
  %private
function ma:search-xforms(
  $head-form as xs:string*,
  $text as xs:string*,
  $include-texts as xs:boolean
) {
  if (empty($head-form) or normalize-space($head-form[1]) eq "") then
    (
      <rest:response>
        <http:response status="{$hsc:bad-request}" message="head-form must be specified"/>
      </rest:response>,
      ma:error-doc("MERR04", "head-form must be specified")
    )
  else if (ma:invalid-text-list($text)) then
    (
      <rest:response>
        <http:response status="{$hsc:bad-request}" message="text contains an invalid text identifier"/>
      </rest:response>,
      ma:error-doc("MERR04", "text contains an invalid text identifier")
    )
  else
    let $started := util:system-time()
    let $head-form := normalize-space($head-form[1])
    let $text := ma:expand-comma-separated-values($text)
    let $finished-pre-processing := util:system-time()

    (: Reuse the same lemma lookup as /wordx. :)
    let $matches := ma:search-word((), $head-form, $text)
    let $finished-search := util:system-time()

    (: Dictionary summary only: group case-insensitively by surface form + POS.
       Individual occurrences are fetched on demand through the paginated /word endpoint. :)
    let $forms :=
      for $match in $matches
      let $word-form := lower-case(normalize-space(string($match)))
      let $pos := string($match/@pos)
      group by $word-form, $pos
      order by $word-form, lower-case($pos)
      return
        <form word-form="{$word-form}" pos="{$pos}" count="{count($match)}">{
          if ($include-texts)
          then attribute text-ids {
            string-join(ma:sort-text-refs(distinct-values($match ! ma:source-text-ref(.)))[. ne ""], ",")
          }
          else ()
        }</form>

    let $finished-grouping := util:system-time()

    return
      <forms xmlns:c="https://dasg.ac.uk/corpus/"
             head-form="{$head-form}"
             count="{count($matches)}"
             form-count="{count($forms)}"
             pre-processing-time="{ma:milliseconds-between($started, $finished-pre-processing)}"
             search-time="{ma:milliseconds-between($finished-pre-processing, $finished-search)}"
             grouping-time="{ma:milliseconds-between($finished-search, $finished-grouping)}">
        {$forms}
      </forms>
};




(:
 : Copy an element whilst adding a `match="true"` attribute to it.
 :
 : @param $element the element to add the attribute to.
 :
 : @return the copied element with the new `match="true"` attribute.
 :)
declare
    %private
function ma:add-match-attribute($element as element()) as element() {
  element { fn:node-name($element) } {
    attribute match { fn:true() },
    $element/@*,
    $element/child::node()
  }
};

(:~
 : Expand string values which themselves may be comma separated values.
 :
 : @param $values the strings to expand
 :
 : @return all values as individual strings in a sequence
 :)
declare
    %private
function ma:expand-comma-separated-values($values as xs:string*) as xs:string* {
  ($values ! (fn:tokenize(., ",") ! fn:normalize-space(.)))[. ne ""]
};

(:~
 : Convert a value to an xs:integer if possible, otherwise return the empty sequence.
 :
 : @param $value the value to convert to an xs:integer
 :
 : @return the xs:integer value or the empty sequence.
 :)
declare
    %private
function ma:safe-string-to-integer($value as item()?) as xs:integer? {
  if ($value castable as xs:integer)
  then
    xs:integer($value)
  else
    ()
};

(:~
 : Creates a simple document containing an error code and message.
 :
 : @param $code the error code
 : @param $message the error message
 :
 : @return the document describing the error.
 :)
declare
  %private
function ma:error-doc($code, $message) as document-node(element(error)) {
  document {
    <error>
      <code>{$code}</code>
      <message>{$message}</message>
    </error>
  }
};

(:~
 : Calculate the number of milliseconds between two times
 :
 : @param $start the start time
 : @param $end the end time
 :
 : @return the result in milliseconds
 :)
declare
  %private
function ma:milliseconds-between($start as xs:time, $end as xs:time)
as xs:numeric {
  ($end - $start) div xs:dayTimeDuration('PT0.001S')
};

