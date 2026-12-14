<?php

/**
 * Device Detector - The Universal Device Detection library for parsing User Agents
 *
 * @link https://matomo.org
 *
 * @license http://www.gnu.org/licenses/lgpl.html LGPL v3 or later
 */

declare(strict_types=1);

namespace DeviceDetector\Cache;

/**
 * Class PhpFileCache
 *
 * Cache that stores every entry as a PHP file returning the cached data (exported using var_export).
 * With opcache enabled the compiled files are kept in shared memory, so loading the parsed regexes
 * in a new process (e.g. every PHP-FPM request) does not require parsing the YAML files again.
 * Loaded entries are additionally kept in memory for the lifetime of the process.
 * Entries never expire, the given lifetime is ignored.
 */
class PhpFileCache implements CacheInterface
{
    /**
     * Prefix of all cache files, used to only remove own files in flushAll()
     */
    private const FILE_PREFIX = 'devicedetector-';

    /**
     * Entries loaded in this process, indexed by file name
     * @var array<string, mixed>
     */
    private static $loaded = [];

    /**
     * @var string
     */
    private $directory;

    /**
     * PhpFileCache constructor.
     *
     * @param string $directory directory to store the cache files in, will be created if it does not exist
     */
    public function __construct(string $directory)
    {
        $this->directory = \rtrim($directory, '/\\');
    }

    /**
     * @inheritdoc
     */
    public function fetch(string $id)
    {
        $file = $this->getFileName($id);

        return $this->load($file) ? self::$loaded[$file] : false;
    }

    /**
     * @inheritdoc
     */
    public function contains(string $id): bool
    {
        return $this->load($this->getFileName($id));
    }

    /**
     * @inheritdoc
     */
    public function save(string $id, $data, int $lifeTime = 0): bool
    {
        $file = $this->getFileName($id);

        // var_export can only restore arrays and scalars, everything else is stored serialized
        $export = $this->isExportable($data)
            ? \var_export($data, true)
            : 'unserialize(' . \var_export(\serialize($data), true) . ')';

        $content = \sprintf("<?php\n\nreturn %s;\n", $export);

        // kept in memory even if the file can't be written, so the data doesn't need to be built again in this process
        self::$loaded[$file] = $data;

        return $this->write($file, $content);
    }

    /**
     * @inheritdoc
     */
    public function delete(string $id): bool
    {
        $file = $this->getFileName($id);

        unset(self::$loaded[$file]);

        return $this->remove($file);
    }

    /**
     * @inheritdoc
     */
    public function flushAll(): bool
    {
        $result = true;

        foreach (\glob($this->directory . DIRECTORY_SEPARATOR . self::FILE_PREFIX . '*.php') ?: [] as $file) {
            unset(self::$loaded[$file]);
            $result = $this->remove($file) && $result;
        }

        return $result;
    }

    /**
     * Loads the entry stored in the given file into memory, returns false if it does not exist
     *
     * @param string $file
     *
     * @return bool
     */
    private function load(string $file): bool
    {
        if (\array_key_exists($file, self::$loaded)) {
            return true;
        }

        if (!\is_file($file)) {
            return false;
        }

        try {
            self::$loaded[$file] = (static function (string $file) {
                return include $file;
            })($file);
        } catch (\Throwable $exception) {
            // a corrupted cache file is treated as a cache miss
            return false;
        }

        return true;
    }

    /**
     * Writes the content to the given file atomically, so concurrent processes never include a partial file
     *
     * @param string $file
     * @param string $content
     *
     * @return bool
     */
    private function write(string $file, string $content): bool
    {
        if (!\is_dir($this->directory) && !@\mkdir($this->directory, 0777, true) && !\is_dir($this->directory)) {
            return false;
        }

        $tmpFile = @\tempnam($this->directory, self::FILE_PREFIX . 'tmp');

        if (false === $tmpFile) {
            return false;
        }

        if (false === @\file_put_contents($tmpFile, $content)) {
            @\unlink($tmpFile);

            return false;
        }

        @\chmod($tmpFile, 0666 & ~\umask());

        if (!@\rename($tmpFile, $file)) {
            @\unlink($tmpFile);

            return false;
        }

        $this->invalidateOpcache($file);

        return true;
    }

    /**
     * @param string $file
     *
     * @return bool
     */
    private function remove(string $file): bool
    {
        $this->invalidateOpcache($file);

        return @\unlink($file) || !\is_file($file);
    }

    /**
     * @param string $file
     */
    private function invalidateOpcache(string $file): void
    {
        if (!\function_exists('opcache_invalidate')) {
            return;
        }

        @\opcache_invalidate($file, true);
    }

    /**
     * @param string $id
     *
     * @return string
     */
    private function getFileName(string $id): string
    {
        // the id is hashed, as it may contain characters not allowed in file names
        return $this->directory . DIRECTORY_SEPARATOR . self::FILE_PREFIX . \md5($id) . '.php';
    }

    /**
     * Returns if the data only consists of arrays and scalars, so it can be restored from var_export
     *
     * @param mixed $data
     *
     * @return bool
     */
    private function isExportable($data): bool
    {
        if (null === $data || \is_scalar($data)) {
            return true;
        }

        if (!\is_array($data)) {
            return false;
        }

        foreach ($data as $value) {
            if (!$this->isExportable($value)) {
                return false;
            }
        }

        return true;
    }
}
