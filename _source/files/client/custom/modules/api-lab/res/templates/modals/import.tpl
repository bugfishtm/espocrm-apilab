<div class="al-modal">
    <div class="al-form-row">
        <label>Source</label>
        <select data-role="type">
            <option value="curl">curl command</option>
            <option value="openapi">OpenAPI / Swagger (JSON or YAML)</option>
            <option value="postman">Postman collection v2</option>
            <option value="har">HAR capture</option>
            <option value="apiLab">API Lab export</option>
        </select>
    </div>

    <div class="al-form-row">
        <label>File</label>
        <input type="file" data-role="file" accept=".json,.yaml,.yml,.har,.txt">
    </div>

    <div class="al-form-row">
        <label>Or paste the document</label>
        <textarea class="al-code-area" rows="10" data-role="payload" spellcheck="false"
            placeholder="curl https://api.example.com/v1/things -H 'Accept: application/json'"></textarea>
    </div>

    <div class="al-form-row">
        <label>Target collection</label>
        <select data-role="collection"></select>
    </div>

    <div class="al-form-row" data-role="har-options" style="display: none;">
        <label>HAR options</label>
        <label class="al-hint"><input type="checkbox" data-role="skipStatic" checked> Skip static assets</label>
        <label class="al-hint"><input type="checkbox" data-role="onlyXhr"> Only XHR and fetch calls</label>
    </div>

    <div class="al-note" data-role="hint"></div>
</div>
