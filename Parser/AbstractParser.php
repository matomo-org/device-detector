<?php

/**
 * Device Detector - The Universal Device Detection library for parsing User Agents
 *
 * @link https://matomo.org
 *
 * @license http://www.gnu.org/licenses/lgpl.html LGPL v3 or later
 */

declare(strict_types=1);

namespace DeviceDetector\Parser;

use DeviceDetector\Cache\CacheInterface;
use DeviceDetector\Cache\StaticCache;
use DeviceDetector\ClientHints;
use DeviceDetector\DeviceDetector;
use DeviceDetector\Yaml\ParserInterface as YamlParser;
use DeviceDetector\Yaml\Spyc;

/**
 * Class AbstractParser
 */
abstract class AbstractParser
{
    /**
     * Holds the path to the yml file containing regexes
     * @var string
     */
    protected $fixtureFile = '';

    /**
     * Holds the internal name of the parser
     * Used for caching
     * @var string
     */
    protected $parserName = '';

    /**
     * Holds the user agent to be parsed
     * @var string
     */
    protected $userAgent = '';

    /**
     * Holds the client hints to be parsed
     * @var ?ClientHints
     */
    protected $clientHints = null;

    /**
     * Contains a list of mappings from names we use to known client hint values
     * @var array<string, array<string>>
     */
    protected static $clientHintMapping = [];

    /**
     * Holds an array with method that should be available global
     * @var array
     */
    protected $globalMethods = [];

    /**
     * Holds an array with regexes to parse, if already loaded
     * @var array
     */
    protected $regexList = [];

    /**
     * Holds the concatenated regex for all items in regex list
     * @var string
     */
    protected $overAllMatch = '';

    /**
     * Holds the concatenated regexes for each chunk of the regex list
     * @var array<int, string>
     */
    protected $chunkMatches = [];

    /**
     * Number of regexes combined into one chunk by getRegexesForUserAgent()
     * @var int
     */
    protected $regexChunkSize = 100;

    /**
     * Indicates how deep versioning will be detected
     * if $maxMinorParts is 0 only the major version will be returned
     * @var int
     */
    protected static $maxMinorParts = 1;

    /**
     * Versioning constant used to set max versioning to major version only
     * Version examples are: 3, 5, 6, 200, 123, ...
     */
    public const VERSION_TRUNCATION_MAJOR = 0;

    /**
     * Versioning constant used to set max versioning to minor version
     * Version examples are: 3.4, 5.6, 6.234, 0.200, 1.23, ...
     */
    public const VERSION_TRUNCATION_MINOR = 1;

    /**
     * Versioning constant used to set max versioning to path level
     * Version examples are: 3.4.0, 5.6.344, 6.234.2, 0.200.3, 1.2.3, ...
     */
    public const VERSION_TRUNCATION_PATCH = 2;

    /**
     * Versioning constant used to set versioning to build number
     * Version examples are: 3.4.0.12, 5.6.334.0, 6.234.2.3, 0.200.3.1, 1.2.3.0, ...
     */
    public const VERSION_TRUNCATION_BUILD = 3;

    /**
     * Versioning constant used to set versioning to unlimited (no truncation)
     */
    public const VERSION_TRUNCATION_NONE = -1;

    /**
     * @var CacheInterface|null
     */
    protected $cache = null;

    /**
     * @var YamlParser|null
     */
    protected $yamlParser = null;

    /**
     * parses the currently set useragents and returns possible results
     *
     * @return array|null
     */
    abstract public function parse(): ?array;

    /**
     * AbstractParser constructor.
     *
     * @param string       $ua
     * @param ?ClientHints $clientHints
     */
    public function __construct(string $ua = '', ?ClientHints $clientHints = null)
    {
        $this->setUserAgent($ua);
        $this->setClientHints($clientHints);
    }

    /**
     * Restore useragent from client hints
     */
    public function restoreUserAgentFromClientHints(): void
    {
        if (null === $this->clientHints) {
            return;
        }

        $deviceModel = $this->clientHints->getModel();

        if ('' === $deviceModel) {
            return;
        }

        // Restore Android User Agent
        if ($this->hasUserAgentClientHintsFragment()) {
            $osVersion = $this->clientHints->getOperatingSystemVersion();
            $this->setUserAgent((string) \preg_replace(
                '(Android (?:10[.\d]*; K|1[1-7]))',
                \sprintf('Android %s; %s', '' !== $osVersion ? $osVersion : '10', $deviceModel),
                $this->userAgent
            ));
        }

        // Restore Desktop User Agent
        if (!$this->hasDesktopFragment()) {
            return;
        }

        $this->setUserAgent((string) \preg_replace(
            ['(X11; Linux x86_64)', '(Windows NT 10\.0; Win64; x64)'],
            [
                \sprintf('X11; Linux x86_64; %s', $deviceModel),
                \sprintf('Windows NT 10.0; Win64; x64; %s', $deviceModel),
            ],
            $this->userAgent
        ));
    }

    /**
     * Set how DeviceDetector should return versions
     * @param int $type Any of the VERSION_TRUNCATION_* constants
     */
    public static function setVersionTruncation(int $type): void
    {
        if (!\in_array($type, [
            self::VERSION_TRUNCATION_BUILD,
            self::VERSION_TRUNCATION_NONE,
            self::VERSION_TRUNCATION_MAJOR,
            self::VERSION_TRUNCATION_MINOR,
            self::VERSION_TRUNCATION_PATCH,
        ], true)
        ) {
            return;
        }

        static::$maxMinorParts = $type;
    }

    /**
     * Sets the user agent to parse
     *
     * @param string $ua user agent
     */
    public function setUserAgent(string $ua): void
    {
        $this->userAgent = $ua;
    }

    /**
     * Sets the client hints to parse
     *
     * @param ?ClientHints $clientHints client hints
     */
    public function setClientHints(?ClientHints $clientHints): void
    {
        $this->clientHints = $clientHints;
    }

    /**
     * Returns the internal name of the parser
     *
     * @return string
     */
    public function getName(): string
    {
        return $this->parserName;
    }

    /**
     * Sets the Cache class
     *
     * @param CacheInterface $cache
     */
    public function setCache(CacheInterface $cache): void
    {
        $this->cache = $cache;
    }

    /**
     * Returns Cache object
     *
     * @return CacheInterface
     */
    public function getCache(): CacheInterface
    {
        if (!empty($this->cache)) {
            return $this->cache;
        }

        return new StaticCache();
    }

    /**
     * Sets the YamlParser class
     *
     * @param YamlParser $yamlParser
     */
    public function setYamlParser(YamlParser $yamlParser): void
    {
        $this->yamlParser = $yamlParser;
    }

    /**
     * Returns YamlParser object
     *
     * @return YamlParser
     */
    public function getYamlParser(): YamlParser
    {
        if (!empty($this->yamlParser)) {
            return $this->yamlParser;
        }

        return new Spyc();
    }

    /**
     * Stores all data needed for parsing in the cache, so following detections don't need to build it
     *
     * Can be used to warm up a persistent cache (e.g. PhpFileCache) on deployment
     */
    public function warmUpCache(): void
    {
        $regexes = $this->getRegexes();

        // some regex lists (e.g. client hints) are lookup tables, that are not matched against the useragent
        if ([] === \array_column($regexes, 'regex')) {
            return;
        }

        $this->getOverAllMatch();
        $this->getChunkMatches();
    }

    /**
     * Returns the result of the parsed yml file defined in $fixtureFile
     *
     * @return array
     */
    protected function getRegexes(): array
    {
        if ([] === $this->regexList) {
            $cacheKey     = $this->buildCacheKey('regexes');
            $cacheContent = $this->getCache()->fetch($cacheKey);

            if (\is_array($cacheContent)) {
                $this->regexList = $cacheContent;
            }

            if ([] === $this->regexList) {
                $parsedContent = $this->getYamlParser()->parseFile(
                    $this->getRegexesDirectory() . DIRECTORY_SEPARATOR . $this->fixtureFile
                );

                if (!\is_array($parsedContent)) {
                    $parsedContent = [];
                }

                $this->regexList = $parsedContent;
                $this->getCache()->save($cacheKey, $this->regexList);
            }
        }

        return $this->regexList;
    }

    /**
     * Builds the cache key for the given parser and type of cached data
     * Removes all characters, that are not allowed by all cache implementations
     *
     * @param string $type type of cached data (e.g. regexes)
     *
     * @return string
     */
    protected function buildCacheKey(string $type): string
    {
        $cacheKey = \sprintf('DeviceDetector-%s-%s-%s', DeviceDetector::VERSION, $type, $this->getName());

        return (string) \preg_replace('/([^a-z0-9_-]+)/i', '', $cacheKey);
    }

    /**
     * Returns the provided name after applying client hint mappings.
     * This is used to map names provided in client hints to the names we use.
     *
     * @param string $name
     *
     * @return string
     */
    protected function applyClientHintMapping(string $name): string
    {
        foreach (static::$clientHintMapping as $mappedName => $clientHints) {
            foreach ($clientHints as $clientHint) {
                if (0 === \strcasecmp($name, $clientHint)) {
                    return $mappedName;
                }
            }
        }

        return $name;
    }

    /**
     * @return string
     */
    protected function getRegexesDirectory(): string
    {
        return \dirname(__DIR__);
    }

    /**
     * Returns if the parsed UA contains the 'Windows NT;', 'X11; Linux x86_64'
     * or 'Macintosh; Intel Mac OS X' fragments
     *
     * @return bool
     *
     * @throws \Exception
     */
    protected function hasDesktopFragment(): bool
    {
        $regexExcludeDesktopFragment = \implode('|', [
            'CE-HTML',
            ' Mozilla/|Andr[o0]id|Tablet|Mobile|iPhone|Windows Phone|ricoh|OculusBrowser',
            'PicoBrowser|Lenovo|compatible; MSIE|Trident/|Tesla/|XBOX|FBMD/|ARM; ?([^)]+)',
            'Steam',
        ]);

        return
            null !== $this->matchUserAgent(
                '(?:Windows (?:NT|IoT)|X11; (?:Linux|CrOS) x86_64|Macintosh; Intel Mac OS X)'
            ) && null === $this->matchUserAgent($regexExcludeDesktopFragment);
    }

    /**
     * Returns if the parsed UA contains the 'Android 10 K;' or Android 10 K Build/` fragment
     *
     * @return bool
     */
    protected function hasUserAgentClientHintsFragment(): bool
    {
        $pattern = '~Android (?:1[0-7][.\d]*; (?:K(?: Build/|[;)])|[A-Za-z0-9]{10}; U;.+)|1[0-7]\)) AppleWebKit~i';

        if (\preg_match($pattern, $this->userAgent)) {
            return false === \stripos($this->userAgent, 'Telegram-Android/');
        }

        return false;
    }

    /**
     * Matches the useragent against the given regex
     *
     * @param string $regex
     *
     * @return ?array
     *
     * @throws \Exception
     */
    protected function matchUserAgent(string $regex): ?array
    {
        $matches = [];

        // only match if useragent begins with given regex or there is no letter before it
        $regex = '#(?:^|[^A-Z0-9_-]|[^A-Z0-9-]_|sprd-|MZ-)(?:' . $regex . ')#i';

        try {
            if (\preg_match($regex, $this->userAgent, $matches)) {
                return $matches;
            }
        } catch (\Exception $exception) {
            throw new \Exception(
                \sprintf("%s\nRegex: %s", $exception->getMessage(), $regex),
                $exception->getCode(),
                $exception
            );
        }

        return null;
    }

    /**
     * @param string $item
     * @param array  $matches
     *
     * @return string
     */
    protected function buildByMatch(string $item, array $matches): string
    {
        $search  = [];
        $replace = [];
        $count   = \count($matches);

        for ($nb = 1; $nb <= $count; $nb++) {
            $search[]  = '$' . $nb;
            $replace[] = $matches[$nb] ?? '';
        }

        return \trim(\str_replace($search, $replace, $item));
    }

    /**
     * Builds the version with the given $versionString and $matches
     *
     * Example:
     * $versionString = 'v$2'
     * $matches = ['version_1_0_1', '1_0_1']
     * return value would be v1.0.1
     *
     * @param string $versionString
     * @param array  $matches
     *
     * @return string
     */
    protected function buildVersion(string $versionString, array $matches): string
    {
        $versionString = $this->buildByMatch($versionString, $matches);
        $versionString = \str_replace('_', '.', $versionString);

        if (self::VERSION_TRUNCATION_NONE !== static::$maxMinorParts
            && \substr_count($versionString, '.') > static::$maxMinorParts
        ) {
            $versionParts  = \explode('.', $versionString);
            $versionParts  = \array_slice($versionParts, 0, 1 + static::$maxMinorParts);
            $versionString = \implode('.', $versionParts);
        }

        return \trim($versionString, ' .');
    }

    /**
     * Tests the useragent against a combination of all regexes
     *
     * All regexes returned by getRegexes() will be reversed and concatenated with '|'
     * Afterwards the big regex will be tested against the user agent
     *
     * Method can be used to speed up detections by making a big check before doing checks for every single regex
     *
     * @return ?array
     *
     * @throws \Exception
     */
    protected function preMatchOverall(): ?array
    {
        if ([] === $this->getRegexes()) {
            return null;
        }

        return $this->matchUserAgent($this->getOverAllMatch());
    }

    /**
     * Returns all regexes returned by getRegexes() reversed and concatenated with '|'
     *
     * @return string
     */
    protected function getOverAllMatch(): string
    {
        if (empty($this->overAllMatch)) {
            $cacheKey     = $this->buildCacheKey('all');
            $overAllMatch = $this->getCache()->fetch($cacheKey);

            if (\is_string($overAllMatch)) {
                $this->overAllMatch = $overAllMatch;
            }

            if (empty($this->overAllMatch)) {
                // reverse all regexes, so we have the generic one first, which already matches most patterns
                $this->overAllMatch = (string) \array_reduce(
                    \array_reverse($this->getRegexes()),
                    static function ($val1, $val2) {
                        return !empty($val1) ? $val1 . '|' . $val2['regex'] : $val2['regex'];
                    }
                );
                $this->getCache()->save($cacheKey, $this->overAllMatch);
            }
        }

        return $this->overAllMatch;
    }

    /**
     * Returns the part of the regex list that may contain the first regex matching the useragent
     *
     * The regex list is split into chunks and the regexes of each chunk are concatenated with '|'.
     * All chunks before the first chunk whose combined regex matches the useragent are skipped, as they
     * cannot contain a matching regex. The remaining regexes are returned starting with that chunk, so
     * callers scanning for the first match still find it even if the combined regex matched although
     * no single regex of the chunk does. This replaces up to one preg_match call per regex with one
     * call per chunk and some calls within the matching chunk.
     *
     * @return array
     *
     * @throws \Exception
     */
    protected function getRegexesForUserAgent(): array
    {
        $regexes      = $this->getRegexes();
        $chunkMatches = $this->getChunkMatches();

        if ([] === $chunkMatches) {
            return $regexes;
        }

        $candidates = [];

        foreach ($chunkMatches as $index => $chunkMatch) {
            if (null !== $this->matchUserAgent($chunkMatch)) {
                return $candidates + \array_slice($regexes, $index * $this->regexChunkSize, null, true);
            }

            if (\PREG_NO_ERROR === \preg_last_error()) {
                continue;
            }

            // the combined regex could not be evaluated (e.g. backtrack or JIT stack limit),
            // so check the regexes of this chunk individually and continue with the next chunks
            $candidates += \array_slice($regexes, $index * $this->regexChunkSize, $this->regexChunkSize, true);
        }

        return $candidates;
    }

    /**
     * Returns the regexes returned by getRegexes() split into chunks, each chunk concatenated with '|'
     * Returns an empty array if the regex list is too short to be split into chunks
     *
     * @return array<int, string>
     */
    protected function getChunkMatches(): array
    {
        if ($this->regexChunkSize < 1 || \count($this->getRegexes()) <= $this->regexChunkSize) {
            return [];
        }

        if (empty($this->chunkMatches)) {
            $cacheKey     = $this->buildCacheKey('chunks' . $this->regexChunkSize);
            $chunkMatches = $this->getCache()->fetch($cacheKey);

            if (\is_array($chunkMatches)) {
                $this->chunkMatches = $chunkMatches;
            }

            if (empty($this->chunkMatches)) {
                foreach (\array_chunk($this->getRegexes(), $this->regexChunkSize) as $chunk) {
                    $this->chunkMatches[] = \implode('|', \array_column($chunk, 'regex'));
                }

                $this->getCache()->save($cacheKey, $this->chunkMatches);
            }
        }

        return $this->chunkMatches;
    }

    /**
     * Compares if two strings equals after lowering their case and removing spaces
     *
     * @param string $value1
     * @param string $value2
     *
     * @return bool
     */
    protected function fuzzyCompare(string $value1, string $value2): bool
    {
        return \str_replace(' ', '', \strtolower($value1)) ===
            \str_replace(' ', '', \strtolower($value2));
    }
}
