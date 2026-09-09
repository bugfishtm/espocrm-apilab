/**
 * Code snippets for the request as it is actually sent.
 *
 * Generated from the prepared request, not from the editor fields - so the
 * snippet contains the interpolated URL, the signed Authorization header and the
 * real body. That makes it useful for handing to someone else, or for checking
 * that the lab and your application are sending the same thing.
 */
define('api-lab:lib/codegen', [], function () {

    const LANGUAGE_LIST = [
        {id: 'curl', label: 'curl'},
        {id: 'httpie', label: 'HTTPie'},
        {id: 'http', label: 'Raw HTTP'},
        {id: 'phpCurl', label: 'PHP - cURL'},
        {id: 'phpGuzzle', label: 'PHP - Guzzle'},
        {id: 'espoPhp', label: 'PHP - EspoCRM job'},
        {id: 'fetch', label: 'JavaScript - fetch'},
        {id: 'axios', label: 'JavaScript - axios'},
        {id: 'node', label: 'Node.js - https'},
        {id: 'python', label: 'Python - requests'},
        {id: 'go', label: 'Go - net/http'},
        {id: 'java', label: 'Java - HttpClient'},
        {id: 'csharp', label: 'C# - HttpClient'},
        {id: 'ruby', label: 'Ruby - net/http'},
        {id: 'powershell', label: 'PowerShell'},
    ];

    function activeHeaders(request) {
        return (request.headers || []).filter(row => row.key && row.enabled !== false);
    }

    function bodyString(request) {
        const body = request.body;

        if (body === null || body === undefined) {
            return null;
        }

        if (typeof body === 'string') {
            return body;
        }

        // Multipart is described rather than serialised; the shape differs per language.
        return null;
    }

    const shellQuote = value => "'" + String(value).replace(/'/g, "'\\''") + "'";
    const doubleQuote = value => '"' + String(value).replace(/(["\\])/g, '\\$1').replace(/\n/g, '\\n') + '"';

    const generators = {
        curl(request) {
            const parts = ['curl -X ' + request.method, '  ' + shellQuote(request.url)];

            activeHeaders(request).forEach(header => {
                parts.push('  -H ' + shellQuote(header.key + ': ' + header.value));
            });

            const body = bodyString(request);

            if (body) {
                parts.push('  --data-raw ' + shellQuote(body));
            }

            if (request.settings && request.settings.followRedirects) {
                parts.push('  --location');
            }

            if (request.settings && request.settings.verifySsl === false) {
                parts.push('  --insecure');
            }

            return parts.join(' \\\n');
        },

        httpie(request) {
            const parts = ['http ' + request.method + ' ' + shellQuote(request.url)];

            activeHeaders(request).forEach(header => {
                parts.push(shellQuote(header.key + ':' + header.value));
            });

            const body = bodyString(request);

            if (body) {
                return 'echo ' + shellQuote(body) + ' | ' + parts.join(' ');
            }

            return parts.join(' ');
        },

        http(request) {
            let path = request.url;
            let host = '';

            try {
                const parsed = new URL(request.url);

                host = parsed.host;
                path = parsed.pathname + parsed.search;
            }
            catch (error) {
                // A relative URL is printed as-is.
            }

            let text = request.method + ' ' + path + ' HTTP/1.1\n';

            if (host) {
                text += 'Host: ' + host + '\n';
            }

            activeHeaders(request).forEach(header => {
                text += header.key + ': ' + header.value + '\n';
            });

            const body = bodyString(request);

            return text + '\n' + (body || '');
        },

        phpCurl(request) {
            let code = "<?php\n\n$handle = curl_init();\n\ncurl_setopt_array($handle, [\n";

            code += "    CURLOPT_URL => " + phpString(request.url) + ",\n";
            code += "    CURLOPT_RETURNTRANSFER => true,\n";
            code += "    CURLOPT_CUSTOMREQUEST => " + phpString(request.method) + ",\n";

            const headers = activeHeaders(request);

            if (headers.length) {
                code += "    CURLOPT_HTTPHEADER => [\n";

                headers.forEach(header => {
                    code += "        " + phpString(header.key + ': ' + header.value) + ",\n";
                });

                code += "    ],\n";
            }

            const body = bodyString(request);

            if (body) {
                code += "    CURLOPT_POSTFIELDS => " + phpString(body) + ",\n";
            }

            const settings = request.settings || {};

            code += "    CURLOPT_TIMEOUT => " + (parseInt(settings.timeout, 10) || 30) + ",\n";
            code += "    CURLOPT_FOLLOWLOCATION => " + (settings.followRedirects ? 'true' : 'false') + ",\n";
            code += "    CURLOPT_SSL_VERIFYPEER => " + (settings.verifySsl === false ? 'false' : 'true') + ",\n";

            code += "]);\n\n$response = curl_exec($handle);\n$status = curl_getinfo($handle, CURLINFO_HTTP_CODE);\n\n" +
                "curl_close($handle);\n\nvar_dump($status, $response);\n";

            return code;
        },

        phpGuzzle(request) {
            let code = "<?php\n\nuse GuzzleHttp\\Client;\n\n$client = new Client();\n\n" +
                "$response = $client->request(\n    " + phpString(request.method) + ",\n    " +
                phpString(request.url) + ",\n    [\n";

            const headers = activeHeaders(request);

            if (headers.length) {
                code += "        'headers' => [\n";

                headers.forEach(header => {
                    code += "            " + phpString(header.key) + " => " + phpString(header.value) + ",\n";
                });

                code += "        ],\n";
            }

            const body = bodyString(request);

            if (body) {
                code += "        'body' => " + phpString(body) + ",\n";
            }

            code += "        'timeout' => " + (parseInt((request.settings || {}).timeout, 10) || 30) + ",\n";
            code += "    ]\n);\n\necho $response->getStatusCode();\necho $response->getBody();\n";

            return code;
        },

        espoPhp(request) {
            let code = "<?php\n\n// Drop-in for a custom EspoCRM job, service or hook.\n\n" +
                "$client = $this->injectableFactory->create(\\Espo\\Modules\\ApiLab\\Core\\HttpClient::class);\n\n" +
                "$result = $client->send([\n";

            code += "    'method' => " + phpString(request.method) + ",\n";
            code += "    'url' => " + phpString(request.url) + ",\n";
            code += "    'headers' => [\n";

            activeHeaders(request).forEach(header => {
                code += "        ['key' => " + phpString(header.key) +
                    ", 'value' => " + phpString(header.value) + "],\n";
            });

            code += "    ],\n";
            code += "    'body' => " + (bodyString(request) ? phpString(bodyString(request)) : 'null') + ",\n";
            code += "    'settings' => ['timeout' => " +
                (parseInt((request.settings || {}).timeout, 10) || 30) + "],\n";
            code += "    'curlOptions' => [],\n]);\n\n// $result['statusCode'], $result['body'], $result['timings']\n";

            return code;
        },

        fetch(request) {
            let code = "const response = await fetch(" + doubleQuote(request.url) + ", {\n";

            code += "    method: " + doubleQuote(request.method) + ",\n";

            const headers = activeHeaders(request);

            if (headers.length) {
                code += "    headers: {\n";

                headers.forEach(header => {
                    code += "        " + doubleQuote(header.key) + ": " + doubleQuote(header.value) + ",\n";
                });

                code += "    },\n";
            }

            const body = bodyString(request);

            if (body) {
                code += "    body: " + doubleQuote(body) + ",\n";
            }

            code += "});\n\nconsole.log(response.status, await response.text());\n";

            return code;
        },

        axios(request) {
            let code = "const response = await axios({\n";

            code += "    method: " + doubleQuote(request.method.toLowerCase()) + ",\n";
            code += "    url: " + doubleQuote(request.url) + ",\n";

            const headers = activeHeaders(request);

            if (headers.length) {
                code += "    headers: {\n";

                headers.forEach(header => {
                    code += "        " + doubleQuote(header.key) + ": " + doubleQuote(header.value) + ",\n";
                });

                code += "    },\n";
            }

            const body = bodyString(request);

            if (body) {
                code += "    data: " + doubleQuote(body) + ",\n";
            }

            code += "});\n\nconsole.log(response.status, response.data);\n";

            return code;
        },

        node(request) {
            let parsedHost = '';
            let parsedPath = request.url;

            try {
                const parsed = new URL(request.url);

                parsedHost = parsed.host;
                parsedPath = parsed.pathname + parsed.search;
            }
            catch (error) {
                // Leave as written.
            }

            let code = "const https = require('https');\n\nconst options = {\n";

            code += "    host: " + doubleQuote(parsedHost) + ",\n";
            code += "    path: " + doubleQuote(parsedPath) + ",\n";
            code += "    method: " + doubleQuote(request.method) + ",\n";
            code += "    headers: {\n";

            activeHeaders(request).forEach(header => {
                code += "        " + doubleQuote(header.key) + ": " + doubleQuote(header.value) + ",\n";
            });

            code += "    },\n};\n\nconst request = https.request(options, response => {\n" +
                "    let data = '';\n\n    response.on('data', chunk => data += chunk);\n" +
                "    response.on('end', () => console.log(response.statusCode, data));\n});\n\n";

            const body = bodyString(request);

            if (body) {
                code += "request.write(" + doubleQuote(body) + ");\n";
            }

            return code + "request.end();\n";
        },

        python(request) {
            let code = "import requests\n\nheaders = {\n";

            activeHeaders(request).forEach(header => {
                code += "    " + pythonString(header.key) + ": " + pythonString(header.value) + ",\n";
            });

            code += "}\n\n";

            const body = bodyString(request);

            if (body) {
                code += "data = " + pythonString(body) + "\n\n";
            }

            code += "response = requests.request(\n    " + pythonString(request.method) +
                ",\n    " + pythonString(request.url) + ",\n    headers=headers,\n";

            if (body) {
                code += "    data=data.encode(),\n";
            }

            const settings = request.settings || {};

            code += "    timeout=" + (parseInt(settings.timeout, 10) || 30) + ",\n";

            if (settings.verifySsl === false) {
                code += "    verify=False,\n";
            }

            return code + ")\n\nprint(response.status_code)\nprint(response.text)\n";
        },

        go(request) {
            const body = bodyString(request);

            let code = 'package main\n\nimport (\n    "fmt"\n    "io"\n    "net/http"\n';

            if (body) {
                code += '    "strings"\n';
            }

            code += ')\n\nfunc main() {\n';

            code += body
                ? '    body := strings.NewReader(' + goString(body) + ')\n\n' +
                    '    request, _ := http.NewRequest(' + goString(request.method) + ', ' +
                    goString(request.url) + ', body)\n'
                : '    request, _ := http.NewRequest(' + goString(request.method) + ', ' +
                    goString(request.url) + ', nil)\n';

            activeHeaders(request).forEach(header => {
                code += '    request.Header.Set(' + goString(header.key) + ', ' + goString(header.value) + ')\n';
            });

            return code + '\n    response, err := http.DefaultClient.Do(request)\n' +
                '    if err != nil {\n        panic(err)\n    }\n    defer response.Body.Close()\n\n' +
                '    payload, _ := io.ReadAll(response.Body)\n\n' +
                '    fmt.Println(response.StatusCode)\n    fmt.Println(string(payload))\n}\n';
        },

        java(request) {
            const body = bodyString(request);

            let code = 'HttpClient client = HttpClient.newHttpClient();\n\n' +
                'HttpRequest request = HttpRequest.newBuilder()\n' +
                '    .uri(URI.create(' + doubleQuote(request.url) + '))\n';

            code += body
                ? '    .method(' + doubleQuote(request.method) +
                    ', HttpRequest.BodyPublishers.ofString(' + doubleQuote(body) + '))\n'
                : '    .method(' + doubleQuote(request.method) + ', HttpRequest.BodyPublishers.noBody())\n';

            activeHeaders(request).forEach(header => {
                code += '    .header(' + doubleQuote(header.key) + ', ' + doubleQuote(header.value) + ')\n';
            });

            return code + '    .build();\n\nHttpResponse<String> response =\n' +
                '    client.send(request, HttpResponse.BodyHandlers.ofString());\n\n' +
                'System.out.println(response.statusCode());\nSystem.out.println(response.body());\n';
        },

        csharp(request) {
            const body = bodyString(request);

            let code = 'using var client = new HttpClient();\n\n' +
                'using var request = new HttpRequestMessage(\n' +
                '    new HttpMethod(' + doubleQuote(request.method) + '),\n' +
                '    ' + doubleQuote(request.url) + ');\n\n';

            activeHeaders(request).forEach(header => {
                if (header.key.toLowerCase() === 'content-type') {
                    return;
                }

                code += 'request.Headers.TryAddWithoutValidation(' +
                    doubleQuote(header.key) + ', ' + doubleQuote(header.value) + ');\n';
            });

            if (body) {
                const contentType = (activeHeaders(request)
                    .find(header => header.key.toLowerCase() === 'content-type') || {}).value || 'application/json';

                code += '\nrequest.Content = new StringContent(\n    ' + doubleQuote(body) +
                    ',\n    Encoding.UTF8,\n    ' + doubleQuote(contentType.split(';')[0]) + ');\n';
            }

            return code + '\nvar response = await client.SendAsync(request);\n\n' +
                'Console.WriteLine((int) response.StatusCode);\n' +
                'Console.WriteLine(await response.Content.ReadAsStringAsync());\n';
        },

        ruby(request) {
            let code = "require 'net/http'\nrequire 'uri'\n\nuri = URI(" + rubyString(request.url) + ")\n\n" +
                "request = Net::HTTPGenericRequest.new(" + rubyString(request.method) +
                ", true, true, uri)\n";

            activeHeaders(request).forEach(header => {
                code += "request[" + rubyString(header.key) + "] = " + rubyString(header.value) + "\n";
            });

            const body = bodyString(request);

            if (body) {
                code += "request.body = " + rubyString(body) + "\n";
            }

            return code + "\nresponse = Net::HTTP.start(uri.hostname, uri.port, use_ssl: uri.scheme == 'https') " +
                "do |http|\n  http.request(request)\nend\n\nputs response.code\nputs response.body\n";
        },

        powershell(request) {
            let code = '$headers = @{\n';

            activeHeaders(request).forEach(header => {
                code += "    '" + header.key.replace(/'/g, "''") + "' = '" +
                    String(header.value).replace(/'/g, "''") + "'\n";
            });

            code += '}\n\n';

            const body = bodyString(request);

            if (body) {
                code += "$body = @'\n" + body + "\n'@\n\n";
            }

            code += "$response = Invoke-WebRequest -Uri '" + String(request.url).replace(/'/g, "''") +
                "' -Method " + request.method + " -Headers $headers";

            if (body) {
                code += ' -Body $body';
            }

            return code + "\n\n$response.StatusCode\n$response.Content\n";
        },
    };

    function phpString(value) {
        return "'" + String(value).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
    }

    function pythonString(value) {
        return '"""' + String(value).replace(/"""/g, '\\"\\"\\"') + '"""';
    }

    function goString(value) {
        return '`' + String(value).replace(/`/g, "` + \"`\" + `") + '`';
    }

    function rubyString(value) {
        return "'" + String(value).replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
    }

    return {
        LANGUAGE_LIST: LANGUAGE_LIST,

        generate(language, request) {
            const generator = generators[language] || generators.curl;

            try {
                return generator(request || {});
            }
            catch (error) {
                return '// The snippet could not be generated: ' + (error.message || error);
            }
        },
    };
});
