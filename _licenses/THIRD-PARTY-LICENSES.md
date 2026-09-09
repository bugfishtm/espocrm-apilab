# 📜 Third-Party Libraries and Licenses

This document lists every third-party component that **API Lab** relies on, together with
its license, its copyright holder and the way this extension makes use of it.

API Lab **vendors no third-party source code**. The repository contains no `vendor/`
directory, no `node_modules/`, no bundled or minified library files and no CDN
references. Everything listed below is either provided by the host EspoCRM installation
at runtime, or is part of the PHP runtime and its extensions on the server.

Cryptographic and protocol signing routines used by the workbench — JWT (HS/RS families),
OAuth 1.0a, OAuth 2.0 and AWS Signature v4 — are implemented directly against PHP's own
`hash_hmac` and `openssl_*` functions. No third-party JWT, OAuth or AWS SDK is bundled or
required.

**API Lab itself is licensed under the GNU General Public License v3.0.** See
[LICENSE.md](../LICENSE.md) in the repository root for the full text.

---

## 📋 Overview

| Component | License | Relationship |
|---|---|---|
| [EspoCRM](#espocrm) | GPL-3.0 (with Section 7 additional terms) | Host application — required |
| [jQuery](#jquery) | MIT | Provided by EspoCRM — used indirectly |
| [Backbone.js](#backbonejs) | MIT | Provided by EspoCRM — used indirectly |
| [Underscore.js](#underscorejs) | MIT | Provided by EspoCRM — used indirectly |
| [Handlebars.js](#handlebarsjs) | MIT | Provided by EspoCRM — used indirectly |
| [Bootstrap](#bootstrap) | MIT | Provided by EspoCRM — CSS classes only |
| [Font Awesome Free](#font-awesome-free) | CC BY 4.0 (icons) / MIT (code) / SIL OFL 1.1 (fonts) | Provided by EspoCRM — icon classes only |
| [cURL / libcurl](#curl--libcurl) | curl license (MIT/X derivative) | PHP `ext-curl` — required |
| [OpenSSL](#openssl) | Apache-2.0 (3.0+) / dual OpenSSL + SSLeay (1.x) | PHP `ext-openssl` — optional |
| [libxml2](#libxml2) | MIT | PHP `ext-dom` / `ext-simplexml` — required |
| [LibYAML](#libyaml) | MIT | PHP `ext-yaml` — optional |
| [Symfony YAML Component](#symfony-yaml-component) | MIT | Alternative to `ext-yaml` — optional |

---

## 🏛️ Host Application

### EspoCRM

API Lab is an EspoCRM extension. It cannot run standalone: it extends EspoCRM's PHP
backend (`Espo\Core\*`, `Espo\ORM\*`, controllers, hooks, scheduled jobs, ACL) and its
JavaScript client framework (`controller`, `views/detail`, `views/modal`, `collection`,
`Espo.Ajax`). All entities, layouts, metadata and translations are ordinary EspoCRM
resources.

Because API Lab is a derivative work of a GPL-3.0 program, it is distributed under the
same license.

| | |
|---|---|
| **License** | GNU General Public License v3.0, with additional terms under Section 7 concerning the EspoCRM name, logo and attribution |
| **Copyright** | © 2014–present Yurii Kuznietsov, Taras Machyshyn, Oleksii Avramenko |
| **Website** | https://www.espocrm.com |
| **Source** | https://github.com/espocrm/espocrm |
| **License text** | https://github.com/espocrm/espocrm/blob/master/LICENSE.txt |
| **Required version** | EspoCRM 8.0.0 or newer |

---

## 🖥️ Client-Side Libraries (provided by EspoCRM)

The following libraries ship with every EspoCRM installation. API Lab does **not** bundle,
redistribute or pin any of them — it runs inside the page EspoCRM has already built. They
are documented here because the extension's client code executes on top of them.

The workbench UI itself is written in plain JavaScript: it renders its own markup, binds
its own `addEventListener` handlers and uses the native `fetch`, `WebSocket` and
`EventSource` browser APIs for the JavaScript engine. No client-side HTTP, templating or
UI library is added by this extension.

### jQuery

Reached indirectly through EspoCRM's view base class (`this.$el`) for a small number of
DOM lookups in the workspace and modal views.

| | |
|---|---|
| **License** | MIT |
| **Copyright** | © OpenJS Foundation and other contributors |
| **Website** | https://jquery.com |
| **License text** | https://github.com/jquery/jquery/blob/main/LICENSE.txt |

### Backbone.js

The foundation of EspoCRM's view, model and collection layer. API Lab's views, controller
and collections inherit from EspoCRM classes that are built on it.

| | |
|---|---|
| **License** | MIT |
| **Copyright** | © 2010–present Jeremy Ashkenas and DocumentCloud |
| **Website** | https://backbonejs.org |
| **License text** | https://github.com/jashkenas/backbone/blob/master/LICENSE |

### Underscore.js

A hard dependency of Backbone.js, and used throughout the EspoCRM client framework.

| | |
|---|---|
| **License** | MIT |
| **Copyright** | © 2009–present Jeremy Ashkenas, DocumentCloud and Investigative Reporters & Editors |
| **Website** | https://underscorejs.org |
| **License text** | https://github.com/jashkenas/underscore/blob/master/LICENSE |

### Handlebars.js

EspoCRM's template engine. API Lab ships `.tpl` files that EspoCRM compiles with
Handlebars; the workbench body itself is rendered as plain markup rather than through
templates.

| | |
|---|---|
| **License** | MIT |
| **Copyright** | © Yehuda Katz |
| **Website** | https://handlebarsjs.com |
| **License text** | https://github.com/handlebars-lang/handlebars.js/blob/master/LICENSE |

### Bootstrap

API Lab's markup uses EspoCRM's existing Bootstrap utility classes (`btn`, `btn-primary`,
`btn-default`, `panel`, …) so the workbench matches the surrounding CRM. No Bootstrap
JavaScript component is instantiated by this extension.

| | |
|---|---|
| **License** | MIT |
| **Copyright** | © 2011–present The Bootstrap Authors |
| **Website** | https://getbootstrap.com |
| **License text** | https://github.com/twbs/bootstrap/blob/main/LICENSE |

### Font Awesome Free

Entity and navigation icons are declared as class names in the extension's `clientDefs`
metadata (`fas fa-flask`, `fas fa-paper-plane`, `fas fa-folder-open`, `fas fa-comments`,
`fas fa-layer-group`, `fas fa-exchange-alt`). The icon font and stylesheet are served by
EspoCRM; no Font Awesome asset is contained in this repository.

| | |
|---|---|
| **License** | Icons: CC BY 4.0 · Code: MIT · Fonts: SIL OFL 1.1 |
| **Copyright** | © Fonticons, Inc. |
| **Website** | https://fontawesome.com |
| **License text** | https://fontawesome.com/license/free |

---

## ⚙️ Server-Side Runtime Dependencies

These are PHP extensions and the system libraries behind them. They are part of the PHP
installation on the CRM host and are not redistributed with this extension.

### cURL / libcurl

**Required.** The entire PHP engine is libcurl: request execution, proxies, TLS
verification toggles, mTLS client certificates, HTTP/1.0 through HTTP/3, custom DNS
resolution, digest and NTLM authentication, redirect handling, the cookie jar and the
per-phase timing figures all come from `curl_setopt_array` / `curl_exec` /
`curl_getinfo`. The workbench also reads `curl_version()` to report what the host's
libcurl build can actually do.

| | |
|---|---|
| **License** | curl license (an MIT/X derivative) |
| **Copyright** | © 1996–present Daniel Stenberg and many contributors |
| **Website** | https://curl.se |
| **License text** | https://curl.se/docs/copyright.html |
| **Used via** | PHP `ext-curl` |

### OpenSSL

**Optional.** Used through `openssl_pkey_get_private()` and `openssl_sign()` for
RS256/RS384/RS512-signed JWT bearer tokens. Without it, every other auth scheme still
works; only RSA-signed JWTs are unavailable. (HMAC-based signing — HS-family JWTs, OAuth
1.0a, AWS SigV4, EspoCRM HMAC — uses PHP's built-in `hash_hmac` and needs no OpenSSL.)

OpenSSL also underpins TLS in libcurl on most builds.

| | |
|---|---|
| **License** | Apache License 2.0 (OpenSSL 3.0 and newer) · dual OpenSSL/SSLeay license (1.x) |
| **Copyright** | © 1998–present The OpenSSL Project Authors; © 1995–1998 Eric A. Young, Tim J. Hudson |
| **Website** | https://www.openssl.org |
| **License text** | https://www.openssl.org/source/license.html |
| **Used via** | PHP `ext-openssl` |

### libxml2

**Required.** Backs `DOMDocument`, `DOMXPath` and `simplexml_load_string()`, which
implement the XPath response extractor and XML body/assertion handling used for SOAP and
plain XML APIs.

| | |
|---|---|
| **License** | MIT |
| **Copyright** | © 1998–2012 Daniel Veillard |
| **Website** | https://gitlab.gnome.org/GNOME/libxml2 |
| **License text** | https://gitlab.gnome.org/GNOME/libxml2/-/blob/master/Copyright |
| **Used via** | PHP `ext-dom`, `ext-simplexml`, `ext-libxml` |

### LibYAML

**Optional.** Used through `yaml_parse()` when importing an OpenAPI 3 / Swagger 2
document written in YAML. JSON OpenAPI documents, and every other import format (curl,
Postman, HAR, native export), need nothing extra.

| | |
|---|---|
| **License** | MIT |
| **Copyright** | © 2017–present Ingy döt Net; © 2006–2016 Kirill Simonov |
| **Website** | https://pyyaml.org/wiki/LibYAML |
| **License text** | https://github.com/yaml/libyaml/blob/master/License |
| **Used via** | PHP `ext-yaml` |

### Symfony YAML Component

**Optional.** Checked as a fallback for YAML OpenAPI import when `ext-yaml` is absent
(`\Symfony\Component\Yaml\Yaml::parse`). It ships with several EspoCRM builds; API Lab
detects it with `class_exists()` and never requires or installs it.

| | |
|---|---|
| **License** | MIT |
| **Copyright** | © 2004–present Fabien Potencier |
| **Website** | https://symfony.com/components/Yaml |
| **License text** | https://github.com/symfony/yaml/blob/7.4/LICENSE |
| **Used via** | Autoloaded from the host installation, if present |

---

## ℹ️ Note on Generated Code Snippets

The `</>` code generator renders a prepared request as a snippet for curl, HTTPie, raw
HTTP, PHP (cURL / Guzzle / an EspoCRM job), JavaScript (fetch / axios), Node, Python, Go,
Java, C#, Ruby and PowerShell.

Those snippets are **text output**. The libraries they mention — Guzzle, axios, Requests
and so on — are not dependencies of API Lab, are not bundled, and are not required for
the extension to run. Their licenses apply only if you choose to use a generated snippet
in a project of your own.

---

## 📮 Corrections

If a component is listed incorrectly, is missing, or its license has changed, please open
an issue at [https://github.com/bugfishtm/espocrm-apilab/issues](https://github.com/bugfishtm/espocrm-apilab/issues),
or contact [security@bugfish.eu](mailto:security@bugfish.eu) for anything license- or
compliance-sensitive.

🐟 Bugfish
