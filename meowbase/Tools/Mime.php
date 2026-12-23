<?php
/**
 * Mime.php - MIME type lookup from extension or finfo
 *
 * Resolves types via MimeData maps, aliases, and PHP finfo. Used when serving
 * downloads or inspecting uploads.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Tools
 */
namespace Paheon\MeowBase2\Tools;

use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class Mime {

    use ErrorCtrl;
    use PropertyCtrl;


    public const ERR_INVALID_FILE = 1;
    public const ERR_MIME_FILE = 2;
    public const ERR_MIME_EXTENSION = 3;
    public const ERR_EMPTY_MIME = 4;
    public const ERR_ALIAS = 5;

    // Optional Shared MIME-Info database paths (Linux); empty when unavailable //
    protected string $globs2File = '';
    protected string $aliasesFile = '';
    protected string $genericIconsFile = '';

    protected array $globs2 = [];
    protected array $aliases = [];
    protected array $genericIcons = [];

    private ?\finfo $finfo = null;

    /**
     * Stores optional Shared MIME-Info file paths, detecting Unix defaults when a path is omitted.
     * Marks the loaded maps as write-denied.
     */
    public function __construct(
        ?string $globs2File = null,
        ?string $aliasesFile = null,
        ?string $genericIconsFile = null,
    ) {
        $this->denyWrite = array_merge($this->denyWrite, ['globs2', 'aliases', 'genericIcons']);
        $this->globs2File = $globs2File ?? self::detectMimeInfoPath('globs2');
        $this->aliasesFile = $aliasesFile ?? self::detectMimeInfoPath('aliases');
        $this->genericIconsFile = $genericIconsFile ?? self::detectMimeInfoPath('generic-icons');
    }

    /**
     * Closes the cached finfo handle when one was opened.
     */
    public function __destruct() {
        if ($this->finfo instanceof \finfo) {
            finfo_close($this->finfo);
            $this->finfo = null;
        }
    }

    /**
     * Detect a readable Shared MIME-Info file on common Unix paths.
     */
    public static function detectMimeInfoPath(string $name): string {
        foreach (['/usr/share/mime/' . $name, '/usr/local/share/mime/' . $name] as $path) {
            if (is_readable($path)) {
                return $path;
            }
        }

        return '';
    }

    /**
     * Returns the built-in extension-to-MIME map from MimeData.
     *
     * @return array<string, string>
     */
    private static function defaultExtensions(): array {
        return MimeData::extensions();
    }

    /**
     * Returns the built-in MIME alias-to-canonical map from MimeData.
     *
     * @return array<string, string>
     */
    private static function defaultAliases(): array {
        return MimeData::aliases();
    }

    /**
     * Looks up $extension in the built-in map after lowercasing and stripping a leading dot.
     * Returns the MIME type, or null when the extension is empty or unknown.
     */
    private static function defaultExtensionToMime(string $extension): ?string {
        $extension = strtolower(ltrim($extension, '.'));
        if ($extension === '') {
            return null;
        }

        return self::defaultExtensions()[$extension] ?? null;
    }

    /**
     * Resolves $alias against the built-in alias map. When $reverse is true, finds an alias for a canonical type.
     * Returns null when no match exists.
     */
    private static function defaultAliasToMime(string $alias, bool $reverse = false): ?string {
        $alias = strtolower(trim($alias));
        $map = self::defaultAliases();

        if (!$reverse) {
            return $map[$alias] ?? null;
        }

        $found = array_search($alias, $map, true);
        return $found !== false ? (string) $found : null;
    }

    /**
     * Returns a generic freedesktop-style icon name from the major type of $mime.
     * Unknown majors fall back to text-x-generic.
     */
    private static function defaultIconFromMime(string $mime): string {
        $mime = strtolower(trim($mime));
        $major = explode('/', $mime, 2)[0] ?? '';

        return match ($major) {
            'image' => 'image-x-generic',
            'audio' => 'audio-x-generic',
            'video' => 'video-x-generic',
            'text' => 'text-x-generic',
            'application' => 'x-office-document',
            'font' => 'font-x-generic',
            'model' => 'text-x-generic',
            default => 'text-x-generic',
        };
    }

    /**
     * Load lines from an optional Shared MIME-Info file into $data.
     */
    private function loadMimeData(string $file, array &$data, bool $extractExt = false, string $sep = ':'): bool {
        if ($data !== []) {
            return true;
        }
        if ($file === '' || !is_readable($file)) {
            return false;
        }

        $srcdata = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($srcdata === false) {
            $this->lastError = "Cannot read file '" . $file . "'!";
            return false;
        }

        foreach ($srcdata as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $partList = explode($sep, $line);
            $cnt = count($partList);
            if ($cnt === 3 || $cnt === 2) {
                if ($extractExt) {
                    $ext = substr($partList[$cnt - 2], 2);
                    $data[$ext] = $partList[$cnt - 1];
                } else {
                    $data[$partList[0]] = $partList[1];
                }
            }
        }

        return $data !== [];
    }

    /**
     * Returns a cached FILEINFO_MIME_TYPE finfo handle, opening it on first use.
     * Returns null when the fileinfo extension is missing or finfo_open fails.
     */
    private function getFinfo(): ?\finfo {
        if ($this->finfo instanceof \finfo) {
            return $this->finfo;
        }
        if (!extension_loaded('fileinfo')) {
            return null;
        }

        $handle = finfo_open(FILEINFO_MIME_TYPE);
        $this->finfo = $handle !== false ? $handle : null;

        return $this->finfo;
    }

    /**
     * Resolve MIME type from file contents via fileinfo / mime_content_type.
     */
    private function mimeFromExistingFile(string $path): ?string {
        $finfo = $this->getFinfo();
        if ($finfo instanceof \finfo) {
            $mime = finfo_file($finfo, $path);
            if (is_string($mime) && $mime !== '' && $mime !== 'application/octet-stream') {
                return $mime;
            }
        }

        if (function_exists('mime_content_type')) {
            $mime = @mime_content_type($path);
            if (is_string($mime) && $mime !== '' && $mime !== 'application/octet-stream') {
                return $mime;
            }
        }

        return null;
    }

    /**
     * Resolve MIME type from a file path, extension, or readable path.
     */
    public function file2Mime(mixed $file): string|false {
        $this->lastError = '';

        if (is_resource($file)) {
            $meta = stream_get_meta_data($file);
            $uri = $meta['uri'] ?? '';
            if (is_string($uri) && $uri !== '' && @is_file($uri)) {
                $file = $uri;
            } else {
                $this->lastError = 'Cannot resolve mime type from stream without a file URI';
                $this->throwException($this->lastError, self::ERR_MIME_FILE);
                return false;
            }
        }

        if (!is_string($file)) {
            $this->lastError = 'Invalid file argument';
            $this->throwException($this->lastError, self::ERR_INVALID_FILE);
            return false;
        }

        if (is_file($file)) {
            $mime = $this->mimeFromExistingFile($file);
            if ($mime !== null) {
                return $mime;
            }

            $extMime = $this->ext2Mime(pathinfo($file, PATHINFO_EXTENSION));
            if ($extMime !== false) {
                return $extMime;
            }

            $this->lastError = 'Cannot resolve mime type for file: ' . $file;
            $this->throwException($this->lastError, self::ERR_MIME_FILE);
            return false;
        }

        $mime = $this->ext2Mime(pathinfo($file, PATHINFO_EXTENSION));
        if ($mime !== false) {
            return $mime;
        }

        $this->lastError = 'Cannot resolve mime type from extension for: ' . $file;
        $this->throwException($this->lastError, self::ERR_MIME_EXTENSION);
        return false;
    }

    /**
     * Resolve MIME type from a file extension (with or without leading dot).
     */
    public function ext2Mime(string $extension): string|false {
        $this->lastError = '';
        $extension = strtolower(ltrim($extension, '.'));

        if ($extension === '') {
            $this->lastError = 'Empty file extension';
            return false;
        }

        $builtin = self::defaultExtensionToMime($extension);
        if ($builtin !== null) {
            return $builtin;
        }

        if ($this->loadMimeData($this->globs2File, $this->globs2, true)) {
            $mime = $this->globs2[$extension] ?? false;
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }

        $this->lastError = 'Unknown file extension: ' . $extension;
        return false;
    }

    /**
     * Resolve a generic freedesktop-style icon name for a MIME type.
     */
    public function mime2Icon(string $mime): string|false {
        $this->lastError = '';
        $mime = trim($mime);
        if ($mime === '') {
            $this->lastError = 'Empty MIME type';
            $this->throwException($this->lastError, self::ERR_EMPTY_MIME);
            return false;
        }

        if ($this->loadMimeData($this->genericIconsFile, $this->genericIcons)) {
            $icon = $this->genericIcons[$mime] ?? false;
            if (is_string($icon) && $icon !== '') {
                return $icon;
            }
        }

        return self::defaultIconFromMime($mime);
    }

    /**
     * Resolve a MIME alias to its canonical type (or reverse lookup).
     */
    public function alias2Mime(string $alias, bool $reverse = false): string|false {
        $this->lastError = '';
        $alias = trim($alias);
        if ($alias === '') {
            $this->lastError = 'Empty MIME alias';
            $this->throwException($this->lastError, self::ERR_ALIAS);
            return false;
        }

        if ($this->loadMimeData($this->aliasesFile, $this->aliases, false, ' ')) {
            if ($reverse) {
                $mime = array_search($alias, $this->aliases, true);
            } else {
                $mime = $this->aliases[$alias] ?? false;
            }
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }

        $builtin = self::defaultAliasToMime($alias, $reverse);
        if ($builtin !== null) {
            return $builtin;
        }

        if (!$reverse && str_contains($alias, '/')) {
            return $alias;
        }

        $this->lastError = 'Cannot resolve mime type by alias: ' . $alias;
        $this->throwException($this->lastError, self::ERR_ALIAS);
        return false;
    }
}
