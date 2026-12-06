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

// Include files
require_once dirname(__DIR__, 2) . "/resources/require.php";
require_once "resources/check_auth.php";

// Check permissions
if (!permission_exists('language_model_view')) {
	echo "access denied";
	exit;
}

// Add multi-lingual support
$language = new text;
$text = $language->get();

// Get the settings
$theme_button_icon_edit = $settings->get('theme', 'button_icon_edit');
$theme_button_icon_add = $settings->get('theme', 'button_icon_add');
$theme_button_icon_upload = $settings->get('theme', 'button_icon_upload');
$theme_button_icon_cancel = $settings->get('theme', 'button_icon_cancel');
$theme_button_icon_delete = $settings->get('theme', 'button_icon_delete');
$theme_button_icon_all = $settings->get('theme', 'button_icon_all');
$theme_button_icon_search = $settings->get('theme', 'button_icon_search');
$theme_button_icon_download = $settings->get('theme', 'button_icon_download');
$theme_button_icon_play = $settings->get('theme', 'button_icon_play');
$theme_button_icon_reset = $settings->get('theme', 'button_icon_reset');

// Use a paperclip icon
$theme_button_icon_upload = 'fa-solid fa-paperclip';

// Get the form values
$request_text = $_REQUEST['request_text'] ?? '';
$model = $_REQUEST['model'] ?? '';

// Get available models
$stream = false;
$assistant = new language_model($stream);
$models = $assistant->get_models();
//view_array($models);

// Create token
$object = new token;
$token = $object->create('language_model_request');

// Include the header
$document['title'] = $text['title-language_model'];
require_once "resources/header.php";

//constrain the markdown headings rendered inside the response pane: the theme's
//h1-h3 sizes are meant for page headings and are far too large in chat output;
//em-based sizes scale with the pane's own text and keep a clear hierarchy
echo "<style>\n";
echo "	#response h1 { font-size: 1.5em; }\n";
echo "	#response h2 { font-size: 1.3em; }\n";
echo "	#response h3 { font-size: 1.15em; }\n";
echo "	#response h4, #response h5, #response h6 { font-size: 1.05em; }\n";
//compact spacing for the rendered markdown: the theme's block margins are
//meant for page content and leave too much air in a chat reply
echo "	#response h1, #response h2, #response h3, #response h4, #response h5, #response h6 { margin: 1.2em 0 0.45em; }\n";
echo "	#response h1:first-child, #response h2:first-child, #response h3:first-child, #response h4:first-child { margin-top: 0; }\n";
echo "	#response p { margin: 0 0 0.5em; }\n";
echo "	#response ul, #response ol { margin: 0.3em 0 0.5em; padding-left: 1.6em; }\n";
echo "	#response li { margin: 0.1em 0; }\n";
echo "	#response blockquote { margin: 0.4em 0; padding: 0 0.8em; border-left: 3px solid #ccc; color: #555; }\n";
echo "	#response pre { margin: 0.4em 0; padding: 0.4em 0.6em; background: rgba(0, 0, 0, 0.04); border-radius: 3px; overflow-x: auto; }\n";
echo "	#response table { border-collapse: collapse; margin: 0.4em 0; }\n";
echo "	#response th, #response td { border: 1px solid #ccc; padding: 2px 6px; }\n";
echo "	#model { max-width: 200px; }\n";
echo "	.card { width: 100%; }\n";
echo "</style>\n";

// Show the content
echo "<div class='action_bar' id='action_bar'>\n";
echo "	<div class='heading'><b>".$text['title-language_model']."</b></div>\n";
echo "	<div class='actions'>\n";

//the model select serves the send button, so it is available to everyone who
//can view the page; only the image upload is permission-gated
echo "<select name=\"model\" id=\"model\" class='formfld'>\n";
echo "<option value=\"\"></option>\n";
if (!empty($models['error'])) {
	//surface the engine's error (server unreachable, invalid key, ...) in the select
	echo "<option value=''>".escape($models['error'])."</option>\n";
}
elseif (!empty($models)) {
	foreach($models as $field) {
		if (!empty($model) && $model == $field['model']) {
			echo "<option value='".escape($field['model'])."' selected='selected'>".escape($field['model'])."</option>\n";
		}
		else {
			echo "<option value='".escape($field['model'])."'>".escape($field['model'])."</option>\n";
		}
	}
}
echo "</select>\n";

if (permission_exists('language_model_upload')) {
	echo "<input name='action' type='hidden' value='upload'>\n";
	echo "<input type='hidden' name='".escape($token['name'])."' value='".escape($token['hash'])."'>\n";

	echo button::create(['type'=>'button','label'=>$text['button-upload'],'icon'=>$theme_button_icon_upload,'id'=>'btn_upload','onclick'=>"$(this).fadeOut(250, function(){ \$('span#form_upload_span').fadeIn(250); document.getElementById('ulfile').click(); });"]);
	echo "					<span id='form_upload_span' style='display: none;'>\n";
	echo button::create(['type' => 'button', 'label' => $text['button-cancel'], 'icon' => $theme_button_icon_cancel, 'id' => 'btn_upload_cancel', 'onclick' => "document.getElementById('form_upload_span').style.display='none'; document.getElementById('filename').value=''; document.getElementById('ulfile').value=''; document.getElementById('btn_upload').style.display='inline';"]);
	echo "					<input type='text' class='txt' style='width: 100px; cursor: pointer;' id='filename' placeholder='Select...' readonly onclick=\"document.getElementById('ulfile').click(); this.blur();\" onfocus='this.blur();'>\n";
	echo "					<input type='file' id='ulfile' name='file' style='display: none;' accept='.png,.jpg,.jpeg,.gif,.webp' onchange=\"document.getElementById('filename').value = this.files[0]?.name || '';\">\n";
	echo "				</span>\n";
}

echo button::create(['type'=>'onclick','label'=>$text['button-send'],'icon'=>$settings->get('theme', 'button_icon_save'),'id'=>'btn_save','onclick'=>'send_request()']);
//stop button: visible only while a request is streaming (see set_streaming())
echo "		<span id='stop_span' style='display: none;'>\n";
echo button::create(['type'=>'button','label'=>$text['button-stop'],'icon'=>$theme_button_icon_delete,'id'=>'btn_stop','onclick'=>'stop_request()']);
echo "		</span>\n";
echo "	</div>\n";
//echo "	<div style='clear: both;'>".$text['description-language_model']."</div>\n";
echo "</div>\n";
echo "<br />\n";

echo "<div class='card'>\n";
echo "		<table style='width: 100%;'>\n";
echo "			<tr>\n";
echo "				<td class=\"vtable3\" style='width: 100%;'>\n";
//response content area: hidden until there is output to show (the JS reveals
//it on the first chunk); the subtle action buttons (copy the raw markdown,
//toggle rendered/raw view) float over its top-right corner and fade in on
//hover. The pane: bounded height with overflow; the top padding reserves one
//line so the floating buttons never cover the first line of output; no custom font — the text
//inherits the application's font (pre-wrap keeps the model's formatting in
//the raw view; apply_view() switches it off for the rendered HTML). The view button's tooltip is English-only (no core
//i18n keys exist for it).
echo "					<div id=\"response_wrap\" style=\"display: none; position: relative;\">\n";
echo "						<div id=\"response_actions\" style=\"position: absolute; top: 4px; right: 4px; z-index: 1; opacity: 0.35; transition: opacity 0.15s ease;\" onmouseover=\"this.style.opacity='1';\" onmouseout=\"this.style.opacity='0.35';\">\n";
echo "							<button type='button' id='btn_copy' title=\"".escape($text['button-copy'])."\" aria-label=\"".escape($text['button-copy'])."\" onclick='copy_response()' style='background: none; border: none; padding: 2px 5px; cursor: pointer; color: #888; font-size: 0.9em; line-height: 1;'><i class='fa-solid fa-copy' aria-hidden='true'></i></button>\n";
echo "							<button type='button' id='btn_view' title='Rendered' aria-label='Rendered' onclick='toggle_view()' style='background: none; border: none; padding: 2px 5px; cursor: pointer; color: #888; font-size: 0.9em; line-height: 1;'><i class='fa-solid fa-code' aria-hidden='true'></i></button>\n";
echo "						</div>\n";
echo "						<div id=\"response\" aria-live=\"polite\" style=\"min-height: 240px; max-height: 480px; overflow-y: auto; padding: 28px 8px 8px 8px; white-space: pre-wrap; overflow-wrap: break-word;\"></div>\n";
echo "					</div>\n";
echo "				</td>\n";
echo "			</tr>\n";
echo "			<tr>\n";
echo "				<td class=\"vtable\">\n";
//status line: shown while the first token is in flight
echo "					<div id=\"response_status\" style=\"display: none; padding: 4px 0; font-style: italic; color: #666;\"></div>\n";
echo "					<textarea name='request_text' id='request_text' class='formfld' rows='8' style='width: 100%; height: 100%;' placeholder='".escape($text['label-language_model_message'] ?? '')."'>".htmlspecialchars($request_text, ENT_QUOTES, 'UTF-8')."</textarea>\n";
echo "				</td>\n";
echo "			</tr>\n";
echo "		</table>\n";
echo "		<br /><br />\n";
echo "</div>\n";
?>

<script>

// CSRF token for the request.php endpoint
const token_name = <?php echo json_encode($token['name']); ?>;
const token_hash = <?php echo json_encode($token['hash']); ?>;

//remember the selected model across refreshes/navigation (localStorage;
//wrapped because private-browsing modes can throw on storage access).
//A server-side selection ($_REQUEST['model']) takes precedence — the saved
//model is only applied when the page did not preselect one.
const MODEL_KEY = 'language_model_selected_model';
function save_selected_model() {
	try {
		localStorage.setItem(MODEL_KEY, document.getElementById('model').value);
	} catch (e) { /* storage unavailable: the preselect simply won't persist */ }
}
(function preselect_model() {
	const select = document.getElementById('model');
	if (select === null) {
		return; //no model select on this page
	}
	select.addEventListener('change', save_selected_model);
	if (select.value !== '') {
		return; //the page already selected a model
	}
	try {
		const saved = localStorage.getItem(MODEL_KEY);
		if (saved !== null) {
			//only select it when the model still exists in the list
			for (const option of select.options) {
				if (option.value === saved) {
					select.value = saved;
					break;
				}
			}
		}
	} catch (e) { /* storage unavailable */ }
})();

//the in-flight request's AbortController (null when idle); also the
//double-submit guard
let controller = null;

//markdown view state: while streaming, the pane shows the live raw text; when
//the response completes it is rendered as HTML (parsedown, via markdown.php)
//unless the user switched to the raw view
let view_rendered = true;   //the user's preference for the finished view
let rendered_html = null;   //the rendered HTML of the current response
let render_epoch = 0;       //invalidates in-flight renders after a new send/toggle
let stopped = false;        //the current stream was aborted by the user

//toggle the send/stop buttons and the status line around a streaming request
function set_streaming(state) {
	document.getElementById('btn_save').disabled = state;
	document.getElementById('stop_span').style.display = state ? '' : 'none';
	const status = document.getElementById('response_status');
	if (state) {
		status.textContent = 'Thinking…';
		status.style.display = '';
	}
	else {
		status.style.display = 'none';
	}
}

//append text to the response pane. A text node keeps this O(chunk) — the old
//innerHTML += re-parsed and re-rendered the whole pane on every chunk — and
//needs no escaping (a text node is never interpreted as HTML).
function append_response(text) {
	const el = document.getElementById('response');
	//the content area is hidden until there is output to show
	document.getElementById('response_wrap').style.display = '';
	el.appendChild(document.createTextNode(text));
	//keep the pane scrolled to the newest output
	el.scrollTop = el.scrollHeight;
	//the first visible output ends the "Thinking…" state
	const status = document.getElementById('response_status');
	if (status.style.display !== 'none') {
		status.style.display = 'none';
	}
}

//fetch the rendered HTML of the raw markdown (markdown.php runs parsedown in
//safe mode — raw HTML in the model's output is escaped server-side)
async function fetch_rendered(text) {
	const formData = new FormData();
	formData.append(token_name, token_hash);
	formData.append('markdown', text);
	const response = await fetch("markdown.php", {
		method: "POST",
		body: formData
	});
	if (!response.ok) {
		throw new Error('HTTP error! status: ' + response.status);
	}
	const data = await response.json();
	if (!data || typeof data.html !== 'string') {
		throw new Error('bad render response');
	}
	return data.html;
}

//show the current view: the rendered HTML when available and preferred,
//otherwise the raw markdown as text (textContent — never interpreted as HTML)
function apply_view() {
	//the view button's tooltip names the current view
	const btn = document.getElementById('btn_view');
	const label = view_rendered ? 'Rendered' : 'Raw';
	btn.title = label;
	btn.setAttribute('aria-label', label);

	const wrap = document.getElementById('response_wrap');
	const el = document.getElementById('response');
	if (controller !== null) {
		return; //streaming: the pane is the live raw text
	}
	if (view_rendered && rendered_html !== null) {
		el.innerHTML = rendered_html;
		//normal, not pre-wrap: parsedown's HTML contains formatting newlines
		//between tags, which pre-wrap would render as extra blank lines
		el.style.whiteSpace = 'normal';
		wrap.style.display = '';
	}
	else if (window.fullResponse !== '') {
		el.textContent = window.fullResponse;
		//plain text: keep the model's own line breaks and indentation
		el.style.whiteSpace = 'pre-wrap';
		wrap.style.display = '';
	}
	else {
		//nothing to show: keep the content area hidden
		wrap.style.display = 'none';
	}
}

function toggle_view() {
	view_rendered = !view_rendered;
	render_epoch++;
	apply_view();
	//when the preference is rendered but nothing has been rendered yet (the
	//stream is still running, or rendering failed), the pane keeps the raw text
}

//called once the stream ended: swap the raw text for the rendered markdown
async function finish_response() {
	if (!view_rendered || window.fullResponse === '') {
		return;
	}
	const epoch = render_epoch;
	try {
		const html = await fetch_rendered(window.fullResponse);
		//drop the result if a new send or a view toggle happened meanwhile
		if (epoch !== render_epoch || controller !== null) {
			return;
		}
		rendered_html = html;
		apply_view();
	}
	catch (e) {
		//rendering failed: keep the raw text in the pane
		console.error('markdown render failed:', e);
	}
}

//copy the raw markdown of the current/last response to the clipboard
async function copy_response() {
	const text = window.fullResponse;
	if (text === '') {
		show_status('Nothing to copy');
		return;
	}
	try {
		if (navigator.clipboard && window.isSecureContext) {
			await navigator.clipboard.writeText(text);
		}
		else {
			//fallback for non-secure contexts (http on a LAN): a hidden textarea
			const ta = document.createElement('textarea');
			ta.value = text;
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild(ta);
			ta.select();
			document.execCommand('copy');
			document.body.removeChild(ta);
		}
		show_status('Copied');
	}
	catch (e) {
		console.error('copy failed:', e);
		show_status('Copy failed');
	}
}

//brief message on the status line (hidden again when idle)
function show_status(text) {
	const status = document.getElementById('response_status');
	status.textContent = text;
	status.style.display = '';
	setTimeout(function () {
		if (controller === null) {
			status.style.display = 'none';
		}
	}, 2000);
}

async function send_request() {
	//guard: an empty prompt is not worth an API round trip
	const request_text = document.getElementById('request_text').value;
	if (request_text.trim() === '') {
		append_response('Error: enter a message first.');
		return;
	}
	//double-submit guard: one request at a time
	if (controller !== null) {
		return;
	}

	const model_element = document.getElementById('model');
	const model = model_element !== null ? model_element.value : '';
	const response_div = document.getElementById('response');

	// Clear previous output (the content area stays hidden until the first chunk)
	response_div.textContent = '';
	document.getElementById('response_wrap').style.display = 'none';
	window.fullResponse = '';
	rendered_html = null;
	render_epoch++;

	const formData = new FormData();
	formData.append(token_name, token_hash);
	const file_input = document.getElementById('ulfile');
	formData.append("stream", true);
	formData.append("model", model);
	formData.append("request_text", request_text);

	if (file_input !== null && file_input.files.length > 0) {
		const file = file_input.files[0];
		//images only: request.php validates uploads with getimagesize() and the
		//engines' vision input accepts images — audio files always fail validation
		const allowed_types = ['image/png', 'image/jpeg', 'image/jpg', 'image/gif', 'image/webp'];
		// Fall back to the file extension when the browser reports an empty MIME type
		const allowed_ext = /\.(png|jpe?g|gif|webp)$/i;
		if (!allowed_types.includes(file.type) && !(file.type === '' && allowed_ext.test(file.name))) {
			//surface the rejection in the response pane, not just the console
			append_response('Error: Only PNG, JPEG, GIF or WebP images are allowed.');
			return;
		}
		formData.append('file', file);
	}

	controller = new AbortController();
	set_streaming(true);
	try {
		const response = await fetch("request.php", {
			method: "POST",
			body: formData,
			signal: controller.signal
		});

		if (!response.ok) {
			throw new Error(`HTTP error! status: ${response.status}`);
		}

		const reader = response.body.getReader();
		const decoder = new TextDecoder();
		let buffer = '';

		while (true) {
			const { done, value } = await reader.read();

			if (done) break;

			buffer += decoder.decode(value, { stream: true });

			// Process complete lines only
			let newlineIndex;
			while ((newlineIndex = buffer.indexOf('\n')) >= 0) {
				const line = buffer.slice(0, newlineIndex).trim();
				buffer = buffer.slice(newlineIndex + 1);

				if (!line) continue;

				let jsonString = line;
				if (jsonString.startsWith('data: ')) {
					jsonString = jsonString.slice(6).trim();
				}

				try {
					const data = JSON.parse(jsonString);
					let content = '';

					if (data.response) {
						content = data.response;
					} else if (data.choices && data.choices[0]?.delta?.content) {
						content = data.choices[0].delta.content;
					} else if (data.error) {
						// Show API/engine/upload errors (e.g. invalid key, unknown model)
						content = (typeof data.error === 'string')
							? data.error
							: (data.error.message || JSON.stringify(data.error));
					}

					if (content) {
						window.fullResponse += content;
						append_response(content);
					}

					if (data.done === true || (data.choices && data.choices[0]?.delta?.finish_reason === 'stop')) {
						buffer = '';  // Clear any remaining buffer
						break;
					}

				} catch (e) {
					// Incomplete JSON, skip
				}
			}
		}
	}
	catch (error) {
		if (error.name === 'AbortError') {
			//stopped by the user: keep whatever arrived and label it; the
			//[stopped] marker is pane-only, the copy text stays clean markdown
			stopped = true;
			append_response('\n[stopped]');
		}
		else {
			console.error('Error:', error);
			//keep any partial output and append the failure
			append_response((window.fullResponse !== '' ? '\n' : '') + 'Error: Failed to fetch response');
		}
	}
	finally {
		controller = null;
		set_streaming(false);
		if (!stopped) {
			//the stream ended normally: swap the raw text for the rendered markdown
			await finish_response();
		}
		stopped = false;
	}
}

function stop_request() {
	if (controller !== null) {
		controller.abort();
	}
}

</script>
<br />
<br />

<?php

//include the footer
require_once "resources/footer.php";
