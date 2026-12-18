# df-rws
DreamFactory Remote Web Service

This is a service library for the DreamFactory platform containing a service for calling remote web services.
This is an add on to the DreamFactory Core library and requires the [df-core repository] (http://github.com/dreamfactorysoftware/df-core).

## Turning off all scripting

With `DF_SCRIPTING_DISABLE=all` (or `true`, `1`, `yes`, `on`), a remote web service is limited to http and https:
- the base URL and the OAuth2 token URL must start with `http://` or `https://`;
- cURL options that use files, sockets or OpenSSL engines of the instance, set the URL or its protocols, or take a
  callback are refused: `CURLOPT_URL`, `CURLOPT_PROTOCOLS`, `CURLOPT_PROTOCOLS_STR`, `CURLOPT_REDIR_PROTOCOLS`,
  `CURLOPT_REDIR_PROTOCOLS_STR`, `CURLOPT_COOKIEFILE`, `CURLOPT_COOKIEJAR`, `CURLOPT_HSTS`, `CURLOPT_ALTSVC`,
  `CURLOPT_NETRC_FILE`, `CURLOPT_UNIX_SOCKET_PATH`, `CURLOPT_ABSTRACT_UNIX_SOCKET`, `CURLOPT_SSLENGINE`,
  `CURLOPT_SSLENGINE_DEFAULT` and every option ending in `FUNCTION`, given by name or number.

Both are checked when the configuration is saved and when the service is called, and answer 503. Other options, such
as timeouts, proxies and TLS settings, work as before. With the setting unset, or naming only some engines, all
options work as before.

## Overview

DreamFactory is a secure, self-hosted enterprise data access platform that provides governed API access to any data source, connecting enterprise applications and on-prem LLMs with role-based access and identity passthrough.
