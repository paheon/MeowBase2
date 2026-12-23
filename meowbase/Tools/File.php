<?php
/**
 * File.php - Filesystem helpers under an optional home path
 *
 * trimPath, isAbsolutePath, genFile with substitutions, getFilePath/Name/Ext,
 * removeAll (recursive), uniqueFile / tempFile, zip and unzip (including from
 * string). setHome() scopes relative operations. Independent utility - not a
 * pipeline.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Tools
 */
namespace Paheon\MeowBase2\Tools;

use Paheon\MeowBase2\Trait\ErrorCtrl;

// File and Url Class //
class File {

    use ErrorCtrl;

    public const ERR_DIRECTORY = 1;
    public const ERR_REMOVE_FILE = 2;
    public const ERR_REMOVE_DIRECTORY = 3;
    public const ERR_TEMP_FILE = 4;
    public const ERR_ZIP_EXTENSION = 5;
    public const ERR_ZIP_ENTRY = 6;
    public const ERR_ZIP_ARCHIVE = 7;
    public const ERR_NOT_FOUND = 8;
    public const ERR_NOT_A_FILE = 9;
    public const ERR_DEST_DIRECTORY = 10;
    public const ERR_OPEN_ZIP = 11;
    public const ERR_EXTRACT = 12;

    // Properties //
    protected ?string     $home;                  // Home path
    protected ?\ZipArchive $zip = null;          // Zip archive object

    // Constructor //
    /**
     * Sets the optional home path and creates a ZipArchive when the zip extension is loaded.
     */
    public function __construct(?string $home = null) {
        //$this->denyWrite = array_merge($this->denyWrite, [ 'urlHome' ]);
        $this->setHome($home);
        $this->zip = class_exists('ZipArchive') ? new \ZipArchive() : null;
    }   

    // Setter //
    /**
     * Resolves $home with realpath when it is non-empty. On realpath failure, clears home and throws ERR_DIRECTORY.
     * After a successful resolve, throws ERR_DIRECTORY and returns if the path exists on disk; otherwise falls through and clears home.
     * A null or empty $home always clears the stored path.
     */
    public function setHome(?string $home = null):void {
        $this->lastError = "";
        if ($home) {
            $resolved = realpath($home);
            if ($resolved === false) {
                $this->home = null;
                $this->throwException("Directory not found: $home", self::ERR_DIRECTORY);
                return;
            }
            $this->home = $this->trimPath($resolved);
            if (substr($this->home, -1) == "/") {
                $this->home = substr($this->home, 0, -1);
            }
            if (file_exists($this->home)) {
                $this->throwException("Directory not found: $home", self::ERR_DIRECTORY);
                return;
            }
        }
        $this->home = null;
    }

    // Set home to current directory //
    /**
     * Sets home to the process current working directory from getcwd().
     */
    public function setHomeToCurrent():void {
        $this->home = getcwd();
    }

    // Trim sperators from path //
    /**
     * Trims $path and collapses runs of slashes and backslashes to a single forward slash.
     */
    public static function trimPath(string $path):string {
        return preg_replace('/[\\\\|\/]+/', '/', trim($path));
    }

    // Check if path is absolute //
    /**
     * Returns true when $path starts with / or with a Windows drive letter such as C:.
     */
    public static function isAbsolutePath(string $path):bool {
        $path = trim($path);
        return ($path !== '' && $path[0] === '/') || (strlen($path) > 1 && preg_match('/^[a-zA-Z]:/i', $path));
    }

    // Build File with home path //
    /**
     * Builds a path from home plus $relativePath after replacing [key] tokens from $substituteList.
     * Returns the trimmed result. Home is omitted when unset.
     */
    public function genFile(string $relativePath, array $substituteList = []):string {
        // Substitute variables //
        $out = "";
        $relativePath = trim($relativePath);
        foreach ($substituteList as $key => $value) {
            $relativePath = str_replace("[".$key."]", $value, $relativePath);
        }   

        // Build file path //
        $out = ($this->home ? $this->home."/" : "").$relativePath;
        $out = $this->trimPath($out);

        return $out;
    }

    // Get file path //
    /**
     * Returns the directory portion of $fileWithPath via pathinfo, or an empty string when missing.
     */
    public static function getFilePath(string $fileWithPath):string {
        $path_parts = pathinfo($fileWithPath);
        return $path_parts['dirname'] ?? "";
    }

    // Get file name //
    /**
     * Returns the basename of $fileWithPath via pathinfo, or an empty string when missing.
     */
    public static function getFileName(string $fileWithPath):string {
        $path_parts = pathinfo($fileWithPath);
        return $path_parts['basename'] ?? "";
    }

    // Get file extension //
    /**
     * Returns the extension of $fileWithPath via pathinfo, or an empty string when missing.
     */
    public static function getFileExt(string $fileWithPath):string {
        $path_parts = pathinfo($fileWithPath);
        return $path_parts['extension'] ?? "";
    }

    // Remove all files in directory and sub-directories //
    /**
     * Deletes files under $directory, optionally recursing and removing directories.
     * When $underHome is true, $directory is resolved with genFile. $ignoreError continues past unlink/rmdir failures.
     * Returns false when the directory is missing or a non-ignored error occurs.
     */
    public function removeAll(string $directory = "", bool $removeDir = true, bool $recursive = true, bool $underHome = true, bool $ignoreError = true):bool {
        $this->lastError = "";

        // Resolve directory path //
        $directory = rtrim($underHome ? $this->genFile($directory) : $this->trimPath($directory), "/");
        if (!$directory || !is_dir($directory)) {
            $this->lastError = "Directory not found: $directory";
            $this->throwException($this->lastError, self::ERR_DIRECTORY);
            return false;
        } if (is_file($directory)) {
            // Remove single file //
            if (!unlink($directory)) {
                if (!$ignoreError) {
                    $this->lastError = "Cannot remove file: $directory";
                    $this->throwException($this->lastError, self::ERR_REMOVE_FILE);
                    return false;
                }
            }
            return true;
        }

        // Remove all files and sub-directories recursively (deepest first) //
        if ($recursive) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $item) {
                $itemPath = $item->getPathname();
                if ($item->isDir()) {
                    if ($removeDir) {
                        if (!@rmdir($itemPath) && !$ignoreError) {
                            $this->lastError = "Cannot remove directory: ".$itemPath;
                            $this->throwException($this->lastError, self::ERR_REMOVE_DIRECTORY);
                            return false;
                        }
                    }
                } else {
                    if (!@unlink($itemPath) && !$ignoreError) {
                        $this->lastError = "Cannot remove file: ".$itemPath;
                        $this->throwException($this->lastError, self::ERR_REMOVE_FILE);
                        return false;
                    }
                }
            }
        } else {
            $files = glob($directory . "/*");
            foreach ($files as $file) {
                if (is_file($file)) {
                    if (!unlink($file) && !$ignoreError) {
                        $this->lastError = "Cannot remove file: ".$file;
                        $this->throwException($this->lastError, self::ERR_REMOVE_FILE);
                        return false;
                    }
                }
            }
        }

        // Finally, remove the main directory itself //
        if ($removeDir) {
            if (!@rmdir($directory) && !$ignoreError) {
                $this->lastError = "Cannot remove directory: ".$directory;
                $this->throwException($this->lastError, self::ERR_REMOVE_DIRECTORY);
                return false;
            }
        }
        return true;
    }

    // Generate a temp file by path and prefix //
    /**
     * Creates a unique empty file with tempnam in $path (system temp dir when empty) and $prefix.
     * Returns the file path, or false when creation fails. The file is not auto-deleted.
     */
    public function uniqueFile(string $path = "", string $prefix = ""):mixed {
        $this->lastError = "";
        $path = (trim($path) === "") ? sys_get_temp_dir() : $path;
        $tmpFile = tempnam($path, $prefix);
        if ($tmpFile === false) {
            $this->lastError = "Cannot create temp file '$tmpFile'!";
            $this->throwException($this->lastError, self::ERR_TEMP_FILE);
            return false;
        }
        return $tmpFile;
    }

    // Create temp file (remove the temp file after close) //
    /**
     * Opens a temporary file with tmpfile, which is removed when the handle is closed.
     * When $filePath is provided, it is set to the stream URI. Returns the handle, or false on failure.
     */
    public function tempFile(?string &$filePath = null):mixed {
        $this->lastError = "";
        $tmpFile = tmpfile();
        if ($tmpFile === false) {
            $this->lastError = "Cannot create temp file!";
            $this->throwException($this->lastError, self::ERR_TEMP_FILE);
            return false;
        }
        if (!is_null($filePath)) {
            $filePath = stream_get_meta_data($tmpFile)['uri'];
        }
        return $tmpFile;
    }


    // Zip files or directories into an archive //
    /**
     * Packs one path or a list of files/directories into $destination.
     * Creates the destination directory when needed. Files are stored by basename; directories keep their folder name.
     * Returns false when zip is unavailable or any add/open/close step fails.
     */
    public function zip(string|array $sources, string $destination, bool $overwrite = true): bool {
        $this->lastError = "";

        // Check if ZipArchive class is available //
        if (!$this->zip) {
            $this->lastError = "ZipArchive class is not available. Enable the zip extension.";
            $this->throwException($this->lastError, self::ERR_ZIP_EXTENSION);
            return false;
        }

        // Create destination directory if it doesn't exist //
        $destination = $this->trimPath($destination);
        $destDir = self::getFilePath($destination);
        if ($destDir && !is_dir($destDir)) {
            if (!@mkdir($destDir, 0755, true)) {
                $this->lastError = "Cannot create destination directory: $destDir";
                $this->throwException($this->lastError, self::ERR_ZIP_ENTRY);
                return false;
            }
        }

        // Create zip file //
        $flags = \ZipArchive::CREATE | ($overwrite ? \ZipArchive::OVERWRITE : 0);
        if ($this->zip->open($destination, $flags) !== true) {
            $this->lastError = "Cannot create or open zip file: $destination";
            $this->throwException($this->lastError, self::ERR_ZIP_ARCHIVE);
            return false;
        }

        // Add sources to zip file //
        $sources = is_array($sources) ? $sources : [$sources];
        foreach ($sources as $source) {
            $source = $this->trimPath($source);
            if (!file_exists($source)) {
                $this->lastError = "Source not found: $source";
                $this->zip->close();
                $this->throwException($this->lastError, self::ERR_NOT_FOUND);
                return false;
            }
            if (is_file($source)) {
                $localName = self::getFileName($source);
                if (!$this->zip->addFile($source, $localName)) {
                    $this->lastError = "Cannot add file to zip: $source";
                    $this->zip->close();
                    $this->throwException($this->lastError, self::ERR_ZIP_ENTRY);
                    return false;
                }
            } else {
                $src = rtrim($source, '/');
                $basePath = $src . '/';
                $baseName = self::getFileName($src);
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($source, \RecursiveDirectoryIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::SELF_FIRST
                );
                foreach ($iterator as $item) {
                    $path = $this->trimPath($item->getPathname());
                    $localPath = $baseName . '/' . substr($path, strlen($basePath));
                    if ($item->isDir()) {
                        $this->zip->addEmptyDir($localPath . '/');
                    } else {
                        $this->zip->addFile($path, $localPath);
                    }
                }
            }
        }
        if (!$this->zip->close()) {
            $this->lastError = "Cannot close zip file: $destination";
            $this->throwException($this->lastError, self::ERR_ZIP_ARCHIVE);
            return false;
        }
        return true;
    }

    // Unzip archive to destination directory //
    /**
     * Extracts $zipFile into $destination. Relative paths are resolved against home.
     * $fileList limits extraction when set. Creates $destination when $createDir is true.
     * Returns false on missing zip support, missing file, or extract failure.
     */
    public function unzip(string $zipFile, string $destination, array|string|null $fileList = null, bool $createDir = true): bool {
        $this->lastError = "";

        // Check if ZipArchive class is available //
        if (!$this->zip) {
            $this->lastError = "ZipArchive class is not available. Enable the zip extension.";
            $this->throwException($this->lastError, self::ERR_ZIP_EXTENSION);
            return false;
        }

        // Resolve paths: use as-is if absolute, otherwise resolve via genFile (home)
        $zipFile = trim($zipFile);
        $destination = rtrim($destination);
        if (!$this->isAbsolutePath($zipFile)) {
            $zipFile = $this->genFile($zipFile);
        } else {
            $zipFile = $this->trimPath($zipFile);
        }
        if (!$this->isAbsolutePath($destination)) {
            $destination = $this->genFile($destination);
        } else {
            $destination = $this->trimPath($destination);
        }
        if (!file_exists($zipFile)) {
            $this->lastError = "Zip file not found: $zipFile";
            $this->throwException($this->lastError, self::ERR_NOT_FOUND);
            return false;
        }

        // Check if zip file is a file //
        if (!is_file($zipFile)) {
            $this->lastError = "Not a file: $zipFile";
            $this->throwException($this->lastError, self::ERR_NOT_A_FILE);
            return false;
        }

        // Create destination directory if it doesn't exist //
        if ($createDir && !is_dir($destination)) {
            if (!@mkdir($destination, 0755, true)) {
                $this->lastError = "Cannot create destination directory: $destination";
                $this->throwException($this->lastError, self::ERR_DEST_DIRECTORY);
                return false;
            }
        }

        $errorCode = $this->zip->open($zipFile);
        if ($errorCode !== true) {
            $this->lastError = "Cannot open zip file: $zipFile [Error Code: $errorCode]";
            $this->throwException($this->lastError, self::ERR_OPEN_ZIP);
            return false;
        }

        if (!$this->zip->extractTo($destination, $fileList)) {
            $this->zip->close();
            $this->lastError = "Cannot extract zip to: $destination";
            $this->throwException($this->lastError, self::ERR_EXTRACT);
            return false;
        }

        $this->zip->close();
        return true;
    }

    // Unzip archive from string //
    /**
     * Writes $zipString to a temporary file, extracts it with unzip, then deletes the temp file.
     * Returns the unzip result, or false when the temp file cannot be created.
     */
    public function unzipFromString(string $zipString, string $destination, array|string|null $fileList = null, bool $createDir = true): bool {

        $this->lastError = "";

        // create a temporary file //
        $tmpFile = $this->uniqueFile("", "zip_");
        if ($tmpFile === false) {
            $this->lastError = "Cannot create temporary file!";
            $this->throwException($this->lastError, self::ERR_TEMP_FILE);
            return false;
        }

        // write the zip string to the temporary file //
        file_put_contents($tmpFile, $zipString);

        // unzip the temporary file //
        $result = $this->unzip($tmpFile, $destination, $fileList, $createDir);
        @unlink($tmpFile);
        return $result;
    }

    // Convert to string //
    /**
     * Returns the stored home path, or an empty string when home is unset.
     */
    public function __toString():string {
        return $this->home ?? "";
    }

}
