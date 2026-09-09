# API Lab — an API testing workbench inside EspoCRM

A complete HTTP/GraphQL/SOAP/WebSocket client built as an EspoCRM extension. Build a
request, sign it with any of twelve auth schemes (plus mTLS client certificates), send it
either from the browser or from the CRM server, assert on the response, and keep every
send in a deletable conversation thread.

Everything is an ordinary EspoCRM entity, so requests, collections, environments and
history get list views, search, filters, mass update, ACL and audit for free.

---

## Installation

Administration → Extensions → upload `ApiLab-1.0.2.zip` → Install.

The installer adds an **API Lab** navigation group, creates the *API Lab Monitor*
scheduled job, and writes the default safety policy into `data/config.php`.

Requirements: EspoCRM 8.0+, PHP 8.1+, the `curl` extension. Verified end-to-end on
EspoCRM 10.0.7 with PHP 8.4. `openssl` is needed only
for RS256-signed JWTs; the `yaml` extension (or Symfony YAML, which ships with several
EspoCRM builds) only for importing YAML OpenAPI documents.

Open the workbench at **API Lab** in the navigation, or at `#ApiLab`.

---

## The four things it stores

| Entity | What it is |
| --- | --- |
| **API Collection** | A group of requests plus shared defaults: base URL, headers, query params, auth, transport settings and variables. |
| **API Request** | One saved call: method, URL, params, headers, body, auth, assertions, extractors and monitor settings. |
| **API Environment** | A named set of variables (`{{host}}`, `{{token}}`, …). Values can be marked *secret*, which masks them in stored history. Holds the OAuth 2.0 token cache. |
| **API Conversation** | A thread of exchanges against one request. Every send appends. Deleting the conversation deletes its exchanges — bodies and tokens included. |

Variables resolve **collection → environment → request → pre-request script**, later
winning. Dynamic helpers need no definition: `{{$guid}}`, `{{$timestamp}}`,
`{{$timestampMs}}`, `{{$isoTimestamp}}`, `{{$date}}`, `{{$randomInt:100}}`,
`{{$randomHex:32}}`, `{{$randomAlpha:8}}`, `{{$randomEmail}}`, `{{$randomBoolean}}`,
`{{$nonce}}`.

---

## Two engines, one request

The engine switch in the URL bar decides **where the bytes leave from**, not how the
request is built. Both engines call the same server-side preparation step, so they send
the same method, URL, headers and body.

**PHP (server)** — libcurl on the CRM host. Full control: proxies, TLS verification
toggles, client certificates, HTTP/1.0 through HTTP/3, custom DNS resolution, digest and
NTLM auth, retries, cookie jar, per-phase timings and a captured transport log. No CORS.

**JavaScript (browser)** — `fetch()` from your own browser. Reaches hosts the server
cannot (your VPN, your localhost), carries your EspoCRM session so you can test the CRM's
own API as yourself, and speaks WebSocket and Server-Sent Events. Subject to CORS, and
the browser refuses to set `Host`, `Cookie`, `User-Agent`, `Content-Length` and friends —
the viewer says explicitly which headers were dropped.

Assertions are always evaluated on the server, for both engines and for the monitor, so a
test cannot pass in one place and fail in another.

---

## Auth

| Scheme | PHP | Browser |
| --- | :-: | :-: |
| Basic, Bearer, API key (header/query/cookie), custom header | ✅ | ✅ |
| JWT bearer — HS256/384/512 | ✅ | ✅ |
| JWT bearer — RS256/384/512 | ✅ | ✅ |
| OAuth 1.0a — HMAC-SHA1, HMAC-SHA256, PLAINTEXT | ✅ | ✅ |
| OAuth 2.0 — client credentials, password, refresh token, authorization code + PKCE | ✅ | ✅ |
| AWS Signature v4 | ✅ | ✅ |
| EspoCRM API key / EspoCRM HMAC | ✅ | ✅ |
| Digest, NTLM | ✅ | — |
| TLS client certificates (mTLS) | ✅ | — |

Signing happens on the server in both cases, which is why the browser column is almost
full: the browser never needs the secret, it just sends the finished headers. OAuth 2.0
tokens are fetched server-side and cached on the environment, so the scheduled monitor
can use them too.

---

## Bodies

None · JSON · Text · XML · HTML · JavaScript · YAML · form URL-encoded · multipart form
data (with real file uploads) · raw binary file · GraphQL (query + variables + operation
name) · raw with no content type.

SOAP is plain XML plus a `SOAPAction` header — the XPath extractor makes the response
usable.

---

## Testing

**Assertions** are declarative rows, not code: pick a source (status, status text,
response time, size, a header, content type, body text, a JSON path, a cookie, redirect
count, transport error) and an operator (30 of them: equality, contains, regex, numeric
comparison, `between`, `inList`, `isJson`, `isXml`, `hasKeys`, `countEquals`, …).

**Extractors** pull a value out of the response — JSON path, header, cookie, regex,
XPath, status or whole body — and write it back as a variable, either for this run or
saved into the environment. That is how a login response chains into every following
request without scripting.

**Pre-request scripts** run in your browser before the send, with `lab.setVar()`,
`lab.getVar()` and `lab.draft`. They are a convenience for interactive work; the
scheduled monitor never runs them, which is why extractors exist.

**Collection runner** — the ▶ button on a collection runs every request in order into a
single conversation, so extractor chains work end to end.

**Monitors** — tick *Monitored* on a request, pick an interval, and the *API Lab Monitor*
scheduled job re-runs it and records the result. Users in *Notify on failure* get a
notification when a check changes between passing and failing — on the transition only,
not every interval.

---

## Import and export

Paste a **curl** command straight into the URL bar and it is parsed into the builder
(“Copy as cURL” from any browser devtools works). The Import dialog additionally takes
**OpenAPI 3 / Swagger 2** (every operation becomes a request, with an example body
generated from its schema and path parameters turned into variables), **Postman v2/v2.1**
collections, **HAR** captures (duplicates collapsed, static assets skipped), and API Lab's
own export format.

Export a collection as JSON from the sidebar, or a conversation from the thread panel.

**Code snippets** — the `</>` button renders the prepared request as curl, HTTPie, raw
HTTP, PHP (cURL / Guzzle / an EspoCRM job), JavaScript (fetch / axios), Node, Python, Go,
Java, C#, Ruby or PowerShell.

---

## Safety

The PHP engine can reach whatever the CRM host can reach. That is the point of it, and it
is also the risk, so it is bounded and the bounds are visible.

* **Sending is admin-only by default.** Non-admins need both ACL access to API Request
  records and `apiLabAllowNonAdminExecution`.
* **Every redirect hop is re-checked** against the policy, and `Authorization`, `Cookie`
  and API-key headers are stripped when a redirect crosses to another origin.
* **Secrets are masked in storage.** Variables marked *secret*, and the credential fields
  of the auth block, are replaced before the exchange is written. The live response shows
  you everything; the stored copy does not.
* **Response bodies are capped** in transit and again in storage.

Policy keys in `data/config.php` (also editable through the workbench):

| Key | Default | Meaning |
| --- | --- | --- |
| `apiLabAllowedSchemes` | `["http","https"]` | Schemes the PHP engine may use. |
| `apiLabHostAllowList` | `[]` | Glob patterns; empty means any host. |
| `apiLabHostDenyList` | `[]` | Glob patterns, checked first. |
| `apiLabBlockPrivateNetworks` | `false` | Resolve and refuse private/loopback/link-local addresses. Off by default because testing an internal API is a main use case. |
| `apiLabMaxTimeout` | `120` | Ceiling for the per-request timeout, seconds. |
| `apiLabMaxResponseSize` | `8388608` | Bytes read from a response. |
| `apiLabMaxStoredBodySize` | `262144` | Bytes kept in the conversation record. |
| `apiLabAllowNonAdminExecution` | `false` | Let non-admins with record access send. |
| `apiLabExchangeRetentionDays` | `0` | Delete exchanges older than this. `0` keeps everything. |

---

## API

Beyond the standard record endpoints for the five entities:

| Method | Endpoint | Purpose |
| --- | --- | --- |
| GET | `ApiLab/action/bootstrap` | Everything the workspace needs, in one call. |
| GET | `ApiLab/action/conversations` | Conversation list, optionally per request. |
| GET | `ApiLab/action/exchanges` | The exchanges of one conversation. |
| POST | `ApiLab/action/prepare` | Resolve a request without sending it. |
| POST | `ApiLab/action/execute` | Send with the PHP engine and record it. |
| POST | `ApiLab/action/record` | Verify and record a browser-engine result. |
| POST | `ApiLab/action/oauthToken` | Fetch an OAuth 2.0 token. |
| POST | `ApiLab/action/oauthAuthorizeUrl` | Build an authorization URL with PKCE. |
| POST | `ApiLab/action/import` | curl / OpenAPI / Postman / HAR / native. |
| GET | `ApiLab/action/export` | Export a collection. |
| GET/POST | `ApiLab/action/settings` | Read or write the safety policy (admin). |
| GET | `ApiLab/action/systemInfo` | What this server's libcurl can actually do. |

`Core\HttpClient` is usable from your own EspoCRM code — the code generator emits a
ready-made snippet for it.

---

## Known limits

* WebSocket and SSE are browser-only; the PHP engine reports that rather than pretending.
* gRPC is out of scope — it needs proto compilation.
* The browser engine cannot report cookies or disable TLS verification; the browser owns
  both. Use the PHP engine.
* HTTP/2 and HTTP/3 depend on how libcurl was built. The workbench reads the real
  capability list from the server and shows it under Settings.
