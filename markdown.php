<?php
/*
 FusionPBX
 Version: MPL 1.1

 The contents of this file are subject to the Mozilla Public License Version
 1.1 (the "License"); you may not use this file except in compliance with
 the License. You may obtain a copy of the License at
 http://www.mozilla.org/MPL/

 Software distributed under the License is distributed on an "AS IS" basis,
 WITHOUT WARRANTY OF ANY KIND, either express or implied. See the License
 for the specific language governing rights and limitations under the
 License.

 The Original Code is FusionPBX

 The Initial Developer of the Original Code is
 Mark J Crane <markjcrane@fusionpbx.com>
 Portions created by the Initial Developer are Copyright (C) 2026
 the Initial Developer. All Rights Reserved.

 Contributor(s):
 Mark J Crane <markjcrane@fusionpbx.com>
*/

//render markdown text (the model's reply) as HTML for the language_model page:
//called by the page's fetch() once a response completes; returns JSON.
//The raw markdown stays client-side — this endpoint only ever renders it.

// Set the content type BEFORE any framework code (as in request.php)
header('Content-Type: application/json');

// Now include files
require_once dirname(__DIR__, 2) . "/resources/require.php";
require_once "resources/check_auth.php";

// Check permissions
if (!permission_exists('language_model_view')) {
	http_response_code(403);
	echo json_encode(['error' => 'access denied']);
	exit;
}

// Validate the token to prevent CSRF (the same token as request.php)
$object = new token;
if (!$object->validate('language_model_request')) {
	http_response_code(403);
	echo json_encode(['error' => 'access denied']);
	exit;
}

//POST only: the endpoint renders text the caller supplies; rejecting other
//methods keeps a future refactor (e.g. reading $_REQUEST) from turning this
//into a GET-reachable renderer
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	http_response_code(405);
	echo json_encode(['error' => 'POST required']);
	exit;
}

//the markdown to render (capped: a model reply is far below this)
$markdown = $_POST['markdown'] ?? '';
if (!is_string($markdown) || strlen($markdown) > 1048576) {
	echo json_encode(['error' => 'invalid or oversized markdown text']);
	exit;
}

//render with parsedown in safe mode: raw HTML in the model's output is
//escaped (setMarkupEscaped + setSafeMode — the same combination the
//call_recordings summaries use), so the returned HTML can never carry
//scripts or event handlers from untrusted model text
require_once dirname(__DIR__, 2) . "/resources/classes/parsedown.php";
$parsedown = new parsedown();
$parsedown->setSafeMode(true);
$parsedown->setMarkupEscaped(true);
$parsedown->setBreaksEnabled(true);

echo json_encode(['html' => $parsedown->text($markdown)]);