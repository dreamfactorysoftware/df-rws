<?php namespace DreamFactory\Core\Rws\Services;

use Config;
use DreamFactory\Core\Contracts\HttpStatusCodeInterface;
use DreamFactory\Core\Contracts\ServiceResponseInterface;
use DreamFactory\Core\Enums\ApiOptions;
use DreamFactory\Core\Enums\HttpStatusCodes;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\InternalServerErrorException;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Services\BaseRestService;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Utility\Environment;
use DreamFactory\Core\Utility\ResourcesWrapper;
use DreamFactory\Core\Utility\ResponseFactory;
use DreamFactory\Core\Utility\ScriptingSetting;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\Curl;
use DreamFactory\Core\Enums\Verbs;
use Log;

class RemoteWeb extends BaseRestService
{
    //*************************************************************************
    //* Members
    //*************************************************************************

    /**
     * @var string
     */
    protected $baseUrl;
    /**
     * @var boolean
     */
    protected $replaceLinks = false;
    /**
     * @var array
     */
    protected $headers;
    /**
     * @var array
     */
    protected $parameters;
    /**
     * @type bool
     */
    protected $cacheEnabled = false;
    /**
     * @var array
     */
    protected $options = [];
    /**
     * @type bool
     */
    protected $implementsAccessList = false;
    /**
     * @type bool
     */
    protected $preserve_forward_trailing_slash = false;
    /**
     * @var OAuth2ClientCredentials|null
     */
    protected $oauth2 = null;

    //*************************************************************************
    //* Methods
    //*************************************************************************

    /**
     * Create a new RemoteWebService
     *
     * @param array $settings settings array
     *
     * @throws \InvalidArgumentException
     */
    public function __construct($settings)
    {
        parent::__construct($settings);
        $this->autoDispatch = false;

        $this->baseUrl = array_get($this->config, 'base_url');
        $this->replaceLinks = array_get($this->config, 'replace_link', false);
        // Validate url setup
        if (empty($this->baseUrl)) {
            // fancy trick to grab the base url from swagger
            $doc = $this->getApiDoc();
            if (!empty($doc) && !empty($host = array_get($doc, 'host'))) {
                if (!empty($protocol = array_get($doc, 'schemes'))) {
                    $protocol = (is_array($protocol) ? current($protocol) : $protocol);
                } else {
                    $protocol = 'http';
                }
                $basePath = array_get($doc, 'basePath', '');
                $this->baseUrl = $protocol . '://' . $host . $basePath;
            }
            if (empty($this->baseUrl)) {
                throw new \InvalidArgumentException('Remote Web Service base url can not be empty.');
            }
        }

        $this->options = (array)array_get($this->config, 'options');
        static::cleanOptions($this->options);
        $this->parameters = (array)array_get($this->config, 'parameters', []);
        $this->headers = (array)array_get($this->config, 'headers', []);

        $this->cacheEnabled = array_get_bool($this->config, 'cache_enabled');
        $this->cacheTTL = intval(array_get($this->config, 'cache_ttl', Config::get('df.default_cache_ttl')));

        $this->implementsAccessList = boolval(array_get($this->config, 'implements_access_list', false));
        $this->preserve_forward_trailing_slash = boolval(array_get($this->config, 'preserve_forward_trailing_slash', false));

        if (OAuth2ClientCredentials::isConfigured($this->config)) {
            $this->oauth2 = new OAuth2ClientCredentials((int)$this->id, $this->config);
        }
    }

    /**
     * Append or replace the Authorization header on the outbound CURLOPT_HTTPHEADER list.
     */
    protected static function setBearerHeader(array &$options, string $token): void
    {
        if (!isset($options[CURLOPT_HTTPHEADER]) || !is_array($options[CURLOPT_HTTPHEADER])) {
            $options[CURLOPT_HTTPHEADER] = [];
        }
        foreach ($options[CURLOPT_HTTPHEADER] as $i => $header) {
            if (stripos($header, 'Authorization:') === 0) {
                unset($options[CURLOPT_HTTPHEADER][$i]);
            }
        }
        $options[CURLOPT_HTTPHEADER] = array_values($options[CURLOPT_HTTPHEADER]);
        $options[CURLOPT_HTTPHEADER][] = 'Authorization: Bearer ' . $token;
    }

    /**
     * @param      $query
     * @param      $key
     * @param      $name
     * @param      $value
     * @param bool $add_to_query
     * @param bool $add_to_key
     */
    protected static function parseArrayParameter(
        &$query,
        &$key,
        $name,
        $value,
        $add_to_query = true,
        $add_to_key = true,
        $use_private = false
    ) {
        if (is_array($value)) {
            foreach ($value as $sub => $subValue) {
                static::parseArrayParameter($query,
                    $cache_key,
                    $name . '[' . $sub . ']',
                    $subValue,
                    $add_to_query,
                    $add_to_key,
                    $use_private);
            }
        } else {
            // Only expand private lookups for admin-configured values.
            // Caller-supplied values resolve public lookups only.
            Session::replaceLookups($value, $use_private);
            $part = urlencode($name);
            if (!empty($value)) {
                $part .= '=' . urlencode($value);
            }
            if ($add_to_query) {
                if (!empty($query)) {
                    $query .= '&';
                }
                $query .= $part;
            }
            if ($add_to_key) {
                if (!empty($key)) {
                    $key .= '&';
                }
                $key .= $part;
            }
        }
    }

    /**
     * @param $config
     * @param $action
     *
     * @return bool
     * @throws \DreamFactory\Core\Exceptions\BadRequestException
     */
    protected static function doesActionApply($config, $action): bool
    {
        $excludeVerbMasks = intval(array_get($config, 'action'));
        $myActionMask = VerbsMask::toNumeric($action);

        return ($excludeVerbMasks & $myActionMask);
    }

    /**
     * @param array $parameters
     * @param string $action
     * @param string $query
     * @param string $cache_key
     * @param array $request_params
     *
     * @return void
     * @throws BadRequestException
     */
    protected static function buildParameterString(array $parameters, string $action, string &$query, string &$cache_key, array $request_params = []): void
    {
        // Using raw query string here to allow for multiple parameters with the same key name.
        // The laravel Request object or PHP global array $_GET doesn't allow that.
        $requestQuery = explode('&', array_get($_SERVER, 'QUERY_STRING'));
        $requestQuery = array_map(function($q) { return urldecode($q); }, $requestQuery);

        // If request is coming from a scripted service then $_SERVER['QUERY_STRING'] will be blank.
        // Therefore need to check the Request object for parameters.
        foreach ($request_params as $pk => $pv) {
            if (is_array($pv)) {
                foreach ($pv as $ipk => $ipv) {
                    $param = $pk.'[' . $ipk . ']=' . $ipv;
                    if (!in_array($param, $requestQuery)) {
                        $requestQuery[] = $param;
                    }
                }
            } else {
                $param = $pk . '=' . $pv;
                $replaceUnderscoreWithDot = str_replace("_", ".", $pk);
                $matchingParam = $replaceUnderscoreWithDot . "=" . $pv;

                // A user might send query params that contain a "." (ex: "name.identifier")
                // And this will create 2 different query params being added to the request being sent from DF
                // To avoid that, we check if the query param we get from Laravel matches the one that exist in $_SERVER
                if (!in_array($param, $requestQuery) && !in_array($matchingParam, $requestQuery)) {
                    $requestQuery[] = $param;
                }
            }
        }

        // inbound parameters from request to be passed on
        foreach ($requestQuery as $q) {
            $pairs = explode('=', $q, 2);
            $name = trim(array_get($pairs, 0));
            $value = trim(array_get($pairs, 1));
            $outbound = true;
            $addToCacheKey = true;
            // unless excluded
            if (!empty($parameters)) {
                foreach ($parameters as $param) {
                    if (array_get_bool($param, 'exclude')) {
                        if (0 === strcasecmp($name, strval(array_get($param, 'name')))) {
                            if (static::doesActionApply($param, $action)) {
                                $outbound = !array_get_bool($param, 'outbound', true);
                                $addToCacheKey = !array_get_bool($param, 'cache_key', true);
                            }
                        }
                    }
                }
            }

            static::parseArrayParameter($query, $cache_key, $name, $value, $outbound, $addToCacheKey);
        }

        // DreamFactory additional outbound parameters
        if (!empty($parameters)) {
            foreach ($parameters as $param) {
                if (!array_get_bool($param, 'exclude')) {
                    if (static::doesActionApply($param, $action)) {
                        $name = array_get($param, 'name');
                        $value = array_get($param, 'value');
                        $outbound = array_get_bool($param, 'outbound', true);
                        $addToCacheKey = array_get_bool($param, 'cache_key', true);

                        static::parseArrayParameter($query, $cache_key, $name, $value, $outbound, $addToCacheKey, true);
                    }
                }
            }
        }
    }

    /**
     * @param array       $headers
     * @param string      $action
     * @param array       $options
     * @param array       $request_headers
     * @param string|null $autoContentType  Auto-add Content-Type header if provided and not already configured
     *
     * @return void
     */
    protected static function addHeaders($headers, $action, &$options, $request_headers = [], $autoContentType = null)
    {
        if (null === array_get($options, CURLOPT_HTTPHEADER)) {
            $options[CURLOPT_HTTPHEADER] = [];
        }

        // Auto-add Content-Type header if detected and not already configured
        if ($autoContentType) {
            $hasContentType = false;
            if (!empty($headers)) {
                foreach ($headers as $header) {
                    if (is_array($header) && 0 === strcasecmp(array_get($header, 'name', ''), 'Content-Type')) {
                        $hasContentType = true;
                        break;
                    }
                }
            }
            if (!$hasContentType) {
                $options[CURLOPT_HTTPHEADER][] = 'Content-Type: ' . $autoContentType;
            }
        }

        // DreamFactory outbound headers, additional and pass through
        if (!empty($headers)) {
            foreach ($headers as $header) {
                if (is_array($header) && static::doesActionApply($header, $action)) {
                    $name = array_get($header, 'name');
                    $value = array_get($header, 'value');
                    // Admin-configured header values may expand private lookups.
                    // Client-supplied values resolve public lookups only.
                    $usePrivate = true;
                    if (array_get_bool($header, 'pass_from_client')) {
                        $usePrivate = false;
                        // Check for Basic Auth pulled into server variable already
                        if ((0 === strcasecmp($name, 'Authorization')) &&
                            (isset($_SERVER['PHP_AUTH_USER']) && isset($_SERVER['PHP_AUTH_PW']))
                        ) {
                            $value =
                                'Basic ' . base64_encode($_SERVER['PHP_AUTH_USER'] . ':' . $_SERVER['PHP_AUTH_PW']);
                        } else {
                            $phpHeaderName = strtoupper(str_replace(['-', ' '], ['_', '_'], $name));
                            // check for non-standard headers (prefix HTTP_) and standard headers like Content-Type
                            // check in $_SERVER for external requests and $request_headers for internal requests
                            $value =
                                array_get($_SERVER, 'HTTP_' . $phpHeaderName,
                                    array_get($_SERVER, $phpHeaderName,
                                        array_get($_SERVER, $name,
                                            array_get($request_headers, 'HTTP_' . $phpHeaderName,
                                                array_get($request_headers, $phpHeaderName,
                                                    array_get($request_headers, $name))))));
                        }
                    }
                    Session::replaceLookups($value, $usePrivate);
                    $options[CURLOPT_HTTPHEADER][] = $name . ': ' . $value;
                }
            }
        }
    }

    /**
     * While all scripting is disabled for this instance, refuses URLs with a scheme other than http or https, and the
     * cURL options that use files, sockets or engines of this instance, set the URL or protocols, or take a callback
     * (see ScriptingSetting::checkCurlOptions()).
     *
     * @param array $config      Service configuration: base_url, oauth_token_url and options
     * @param bool  $withLookups Whether URLs may still hold lookup references, as in a configuration being saved
     *
     * @throws \DreamFactory\Core\Exceptions\ServiceUnavailableException
     */
    public static function checkConfigAvailable(array $config, $withLookups = false)
    {
        ScriptingSetting::checkHttpUrl(array_get($config, 'base_url'), 'A base URL', $withLookups);
        ScriptingSetting::checkHttpUrl(array_get($config, 'oauth_token_url'), 'An OAuth2 token URL', $withLookups);
        ScriptingSetting::checkCurlOptions(array_get($config, 'options'));
    }

    protected static function cleanOptions(&$options)
    {
        /**
         * 2016-01-21 GHA
         * Add support for proxying remote web service request using configurable CURL options
         */
        if (!empty($options)) {
            $clearKeys = [];
            foreach ($options as $key => $value) {
                if (is_string($value) && (0 === stripos($value, 'CURL')) && defined($value)) {
                    $value = constant($value);
                }
                // all cURL options must be integers
                if (!is_numeric($key)) {
                    if (defined($key)) {
                        $options[constant($key)] = $value;
                        $clearKeys[] = $key;
                    } else {
                        throw new InternalServerErrorException("Invalid configuration: $key is not a defined option.");
                    }
                } else {
                    $options[intval($key)] = $value;
                    $clearKeys[] = $key;
                }
            }
            foreach ($clearKeys as $key) {
                unset($options[$key]);
            }
        }
    }

    public function getAccessList()
    {
        $list = parent::getAccessList();

        $paths = array_keys((array)array_get($this->getApiDoc(), 'paths'));
        foreach ($paths as $path) {
            // drop service from path
            if (!empty($path = ltrim($path, '/'))) {
                $list[] = $path;
                $path = explode("/", $path);
                end($path);
                while ($level = prev($path)) {
                    $list[] = $level . '/*';
                }
            }
        }

        natsort($list);

        return array_values(array_unique($list));
    }

    /**
     * @throws \DreamFactory\Core\Exceptions\RestException
     * @return ServiceResponseInterface
     */
    protected function processRequest()
    {
        if (!$this->implementsAccessList &&
            (Verbs::GET === $this->action) &&
            ($this->request->getParameterAsBool(ApiOptions::AS_ACCESS_LIST))
        ) {
            $result = ResourcesWrapper::wrapResources($this->getAccessList());

            return ResponseFactory::create($result);
        }

        static::checkConfigAvailable([
            'base_url'        => $this->baseUrl,
            'oauth_token_url' => array_get($this->config, 'oauth_token_url'),
            'options'         => $this->options,
        ]);

        $query = '';
        $cacheQuery = '';
        $options = $this->options;

        // Check if this is a JSON content type request (needed for header and body handling)
        $contentType = $this->request->getContentType();
        $isJsonRequest = $contentType && (
            stripos($contentType, 'application/json') !== false ||
            stripos($contentType, '+json') !== false
        );

        //	set outbound headers
        // For JSON requests, auto-add Content-Type header if not already configured
        $autoContentType = $isJsonRequest ? $contentType : null;
        $this->addHeaders($this->headers, $this->action, $options, $this->request->getHeaders(), $autoContentType);

        //  set outbound parameters
        $this->buildParameterString($this->parameters, $this->action, $query, $cacheQuery,
            $this->request->getParameters());

        // Get raw request content
        $data = $this->request->getContent();

        if(empty($data)){
            // Get multipart/form-data post or parsed input
            $data = $this->request->input();
        }

        if(empty($data) || is_array($data)) {
            if(empty($data)){
                $data = [];
            }

            // For JSON requests, if we have array data (from parsed input),
            // re-encode it as JSON string to preserve the original format
            if ($isJsonRequest && !empty($data) && is_array($data)) {
                $data = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } else {
                // Get multipart/form-data uploaded file post
                $fileUploads = $this->request->getFile();
                foreach ($fileUploads as $key => $fileUpload) {
                    if (!empty($fileUpload)) {
                        $path = array_get($fileUpload, 'tmp_name');
                        $type = array_get($fileUpload, 'type');
                        $name = array_get($fileUpload, 'name');
                        $data[$key] = new \CURLFile($path, $type, $name);
                    }
                }
            }
        }

        $resource = array_map('rawurlencode', $this->resourceArray);
        if (!empty($resource)) {
            $url = rtrim($this->baseUrl, '/') . '/' . implode('/', $resource);
            if ($this->preserve_forward_trailing_slash) {
                $url  = rtrim($url,"/") . '/';
            }
        } else {
            $url = $this->baseUrl;
        }

        if (!empty($query)) {
            $splicer = str_contains($this->baseUrl, '?') ? '&' : '?';
            $url .= $splicer . $query;
        }

        $cacheKey = '';
        if ($this->cacheEnabled) {
            switch ($this->action) {
                case Verbs::GET:
                    // build cache_key
                    $cacheKey = $this->action . ':' . $this->name;
                    if ($resource) {
                        $cacheKey .= ':' . implode('.', $resource);
                    }
                    if (!empty($cacheQuery)) {
                        $cacheKey .= ':' . $cacheQuery;
                    }
                    $cacheKey = hash('sha256', $cacheKey);

                    if (null !== $result = $this->getFromCache($cacheKey)) {
                        static::noteCacheHit();

                        return $result;
                    }
                    break;
            }
        }

        if ($this->oauth2) {
            static::setBearerHeader($options, $this->oauth2->getAccessToken());
        }

        // Do not follow redirects unless the service is explicitly configured to.
        // This keeps the connector from chasing a Location target chosen by the remote host.
        if (!array_key_exists(CURLOPT_FOLLOWLOCATION, $options)) {
            $options[CURLOPT_FOLLOWLOCATION] = false;
            $options[CURLOPT_MAXREDIRS] = 0;
        }

        Log::debug('Outbound HTTP request: ' . $this->action . ': ' . $url);

        // Disable JSON auto-decode to pass raw response through without decode/re-encode cycle.
        // This avoids potential encoding issues and preserves the exact response from the remote service.
        Curl::setAutoDecodeJson(false);
        Curl::setDecodeToArray(true);
        $result = Curl::request($this->action, $url, $data, $options);

        // If backend rejected the token (likely mid-flight revocation), drop the
        // cached token and retry once with a freshly acquired one.
        if ($this->oauth2 && Curl::getLastHttpCode() === 401) {
            Log::info('RWS backend returned 401; invalidating OAuth2 token cache and retrying once.');
            $this->oauth2->invalidateCache();
            static::setBearerHeader($options, $this->oauth2->getAccessToken());
            $result = Curl::request($this->action, $url, $data, $options);
        }

        Curl::setAutoDecodeJson(true);  // Reset to default for other services
        $resultHeaders = Curl::getLastResponseHeaders();

        // Debug: Log response info to trace truncation issues
        $curlInfo = Curl::getInfo();
        Log::debug('RWS CURL DEBUG: size_download=' . array_get($curlInfo, 'size_download') .
            ', download_content_length=' . array_get($curlInfo, 'download_content_length') .
            ', result_type=' . gettype($result) .
            ', result_length=' . (is_string($result) ? strlen($result) : (is_array($result) ? 'array:' . count($result) : 'other')));

        if (false === $result) {
            $error = Curl::getError();
            $code = array_get($error, 'code', 500);
            $status = $code;
            //  In case the status code is not a valid HTTP Status code
            if (!in_array($status, HttpStatusCodes::getDefinedConstants())) {
                //  Do necessary translation here. Default is Internal server error.
                $status = HttpStatusCodeInterface::HTTP_INTERNAL_SERVER_ERROR;
            }

            throw new RestException($status, array_get($error, 'message'), $code);
        }

        $status = Curl::getLastHttpCode();
        if ($status >= 300) {
            if (!is_string($result)) {
                $result = json_encode($result);
            }

            throw new RestException($status, $result, $status);
        }

        $contentType = Curl::getInfo('content_type');
        $result = $this->fixLinks($result);
        if ('chunked' === array_get(array_change_key_case($resultHeaders, CASE_LOWER), 'transfer-encoding')) {
            // don't relay this header through to client as it isn't handled well in some cases
            unset($resultHeaders['Transfer-Encoding']); // normal header case
            unset($resultHeaders['transfer-encoding']); // Restlet has all lower for this header
        }

        // Debug: Check data integrity before response creation
        if (is_array($result)) {
            $reEncoded = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $jsonError = json_last_error();
            Log::debug('RWS RESPONSE DEBUG: re-encoded_length=' . strlen($reEncoded) .
                ', json_error=' . $jsonError .
                ', json_error_msg=' . json_last_error_msg() .
                ', last_100_chars=' . substr($reEncoded, -100));
        }

        $response = ResponseFactory::create($result, $contentType, $status, $resultHeaders);

        if ($this->cacheEnabled) {
            switch ($this->action) {
                case Verbs::GET:
                    $this->addToCache($cacheKey, $result);
                    break;
            }
        }

        return $response;
    }

    /**
     * Replaces any hyper links referencing any DF remote web service's base url
     * with the link to the corresponding DF service itself to ensure DF rws works
     * as the gateway to all remote service calls.
     *
     * @param $result
     *
     * @return mixed
     */
    protected function fixLinks($result)
    {
        if (false === $this->replaceLinks) {
            return $result;
        }

        $isArray = false;
        $string = '';
        if (is_array($result)) {
            $string = json_encode($result, JSON_UNESCAPED_SLASHES);
            $isArray = true;
        } elseif (is_string($result)) {
            $string = $result;
        }

        $myUri = Environment::getURI();

        $allRws = Service::whereType('rws')->whereIsActive(1)->get()->all();
        if (!empty($allRws)) {
            /** @var Service $rws */
            foreach ($allRws as $rws) {
                $config = $rws->getConfigAttribute();
                $baseUrl = trim(array_get($config, 'base_url'), '/');
                $dfUrl = trim($myUri, '/') . '/api/v2/' . $rws->name;
                $string = str_replace($baseUrl, $dfUrl, $string);
            }
        }

        return ($isArray) ? json_decode($string, true) : $string;
    }

    protected function getEventName()
    {
        if (!empty($this->resourcePath) && (null !== $match = $this->matchEventPath($this->resourcePath))) {
            return parent::getEventName() . '.' . $match['path'];
        }

        return parent::getEventName();
    }

    protected function getEventResource()
    {
        if (!empty($this->resourcePath) && (null !== $match = $this->matchEventPath($this->resourcePath))) {
            return $match['resource'];
        }

        return parent::getEventResource();
    }

    protected function matchEventPath($search)
    {
        $paths = array_keys((array)array_get($this->getApiDoc(), 'paths'));
        $pieces = explode('/', $search);
        foreach ($paths as $path) {
            // drop service from path
            $path = trim(strstr(trim($path, '/'), '/'), '/');
            $pathPieces = explode('/', $path);
            if (count($pieces) === count($pathPieces)) {
                if (empty($diffs = array_diff($pathPieces, $pieces))) {
                    return ['path' => str_replace('/', '.', trim($path, '/')), 'resource' => null];
                }

                $resources = [];
                foreach ($diffs as $ndx => $diff) {
                    if (!str_starts_with($diff, '{')) {
                        // not a replacement parameters, see if another path works
                        continue 2;
                    }

                    $resources[$diff] = $pieces[$ndx];
                }

                return ['path' => str_replace('/', '.', trim($path, '/')), 'resource' => $resources];
            }
        }

        return null;
    }

    /** @inheritdoc */
    public function getApiDocInfo()
    {
        return ['paths' => [], 'components' => []];
    }

    /** The class that takes request statistics notes (replaceable in tests). */
    protected static string $statisticsNotes = StatContext::class;

    /**
     * Notes, for request statistics, that the running call was answered from the response cache. Does nothing when
     * the installed df-core has no request statistics (or no such note), and never throws.
     */
    protected static function noteCacheHit(): void
    {
        try {
            $class = self::$statisticsNotes;
            if (class_exists($class) && method_exists($class, 'cacheHit')) {
                $class::cacheHit();
            }
        } catch (\Throwable $e) {
            // statistics never change the response
        }
    }
}
