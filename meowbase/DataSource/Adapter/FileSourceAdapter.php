<?php
/**
 * FileSourceAdapter.php - File as a list of associative arrays
 *
 * Loads a whole file into ArraySourceAdapter, mutates via WhereMatcher, and
 * rewrites the file. Format is JSON, CSV, or serialize (constructor constant).
 * Missing file reads as []. Invalid payload yields lastError and an empty
 * result. Single-process only.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\DataSource\Adapter
 */
namespace Paheon\MeowBase2\DataSource\Adapter;

use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class FileSourceAdapter implements SourceAdapterInterface {

    use PropertyCtrl;
    use ErrorCtrl;

    public const JSON = 'json';
    public const CSV = 'csv';
    public const SERIALIZE = 'serialize';

    public const ERR_READ_FAILED = 1;
    public const ERR_WRITE_FAILED = 2;
    public const ERR_UNKNOWN_FORMAT = 3;
    public const ERR_INVALID_JSON = 4;
    public const ERR_ENCODE_JSON = 5;
    public const ERR_INVALID_CSV = 6;
    public const ERR_ENCODE_CSV = 7;
    public const ERR_INVALID_SERIALIZED = 8;

    private const UTF8_BOM = "\xEF\xBB\xBF";

    protected string $path;
    protected string $format;

    /**
     * Binds this adapter to a file path and format (json, csv, or serialize).
     * The file is not read until the first select or write.
     */
    public function __construct(string $path, string $format) {
        $this->denyWrite = array_merge($this->denyWrite, ['path', 'format']);
        $this->path = $path;
        $this->format = $format;
    }

    /**
     * Always true: writes rewrite the backing file.
     */
    public function canWrite(): bool {
        return true;
    }

    /**
     * Loads the file into an ArraySourceAdapter and returns matching rows.
     * A missing file is treated as an empty list.
     */
    public function select(?array $columns = null, ?array $where = null): array {
        return $this->load()->select($columns, $where);
    }

    /**
     * Loads the file and returns the first matching row, or null.
     */
    public function get(?array $columns = null, ?array $where = null): ?array {
        return $this->load()->get($columns, $where);
    }

    /**
     * Loads the file and returns true when at least one row matches $where.
     */
    public function has(?array $where = null): bool {
        return $this->load()->has($where);
    }

    /**
     * Loads the file and returns how many rows match $where.
     */
    public function count(?array $where = null): int {
        return $this->load()->count($where);
    }

    /**
     * Loads the file, appends $row in memory, then rewrites the file.
     * Returns false when the load or save failed.
     */
    public function insert(array $row): bool {
        $inner = $this->load();
        if ($this->lastError !== '') {
            return false;
        }
        $ok = $inner->insert($row);
        if (!$this->save($inner)) {
            return false;
        }
        return $ok;
    }

    /**
     * Loads the file, merges $data into matching rows, then rewrites the file.
     * Returns the changed-row count, or 0 when load or save failed.
     */
    public function update(array $data, ?array $where = null): int {
        $inner = $this->load();
        if ($this->lastError !== '') {
            return 0;
        }
        $n = $inner->update($data, $where);
        if (!$this->save($inner)) {
            return 0;
        }
        return $n;
    }

    /**
     * Loads the file, removes matching rows, then rewrites the file.
     * Returns the deleted-row count, or 0 when load or save failed.
     */
    public function delete(?array $where = null): int {
        $inner = $this->load();
        if ($this->lastError !== '') {
            return 0;
        }
        $n = $inner->delete($where);
        if (!$this->save($inner)) {
            return 0;
        }
        return $n;
    }

    /**
     * Reads and decodes the file into an ArraySourceAdapter. Unknown format,
     * read failure, or invalid payload set lastError and return an empty adapter.
     * A missing file is an empty list with lastError cleared.
     */
    protected function load(): ArraySourceAdapter {
        if (!$this->isKnownFormat()) {
            $this->failFormat();
            return new ArraySourceAdapter();
        }
        if (!is_file($this->path)) {
            $this->lastError = '';
            return new ArraySourceAdapter();
        }
        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            $this->lastError = 'FileSourceAdapter: cannot read file: ' . $this->path;
            $this->throwException($this->lastError, self::ERR_READ_FAILED);
            return new ArraySourceAdapter();
        }
        $rows = $this->decode($raw);
        if ($rows === null) {
            return new ArraySourceAdapter();
        }
        $this->lastError = '';
        return new ArraySourceAdapter($rows);
    }

    /**
     * Encodes the inner adapter's rows and writes them to the file.
     * Returns false on unknown format, encode failure, or write failure.
     */
    protected function save(ArraySourceAdapter $inner): bool {
        if (!$this->isKnownFormat()) {
            $this->failFormat();
            return false;
        }
        $encoded = $this->encode($inner->allRows());
        if ($encoded === null) {
            return false;
        }
        $written = @file_put_contents($this->path, $encoded);
        if ($written === false) {
            $this->lastError = 'FileSourceAdapter: cannot write file: ' . $this->path;
            $this->throwException($this->lastError, self::ERR_WRITE_FAILED);
            return false;
        }
        $this->lastError = '';
        return true;
    }

    /**
     * Returns true when $format is json, csv, or serialize.
     */
    private function isKnownFormat(): bool {
        return $this->format === self::JSON
            || $this->format === self::CSV
            || $this->format === self::SERIALIZE;
    }

    /**
     * Sets lastError for an unknown format and may throw ERR_UNKNOWN_FORMAT.
     */
    private function failFormat(): void {
        $this->lastError = 'FileSourceAdapter: unknown format: ' . $this->format;
        $this->throwException($this->lastError, self::ERR_UNKNOWN_FORMAT);
    }

    /**
     * Decodes file contents according to $format. Returns null when the format
     * is unknown or decoding fails.
     *
     * @return list<array<string, mixed>>|null
     */
    private function decode(string $raw): ?array {
        return match ($this->format) {
            self::JSON => $this->decodeJson($raw),
            self::CSV => $this->decodeCsv($raw),
            self::SERIALIZE => $this->decodeSerialize($raw),
            default => null,
        };
    }

    /**
     * Encodes rows according to $format. Returns null when the format is
     * unknown or encoding fails.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function encode(array $rows): ?string {
        return match ($this->format) {
            self::JSON => $this->encodeJson($rows),
            self::CSV => $this->encodeCsv($rows),
            self::SERIALIZE => $this->encodeSerialize($rows),
            default => null,
        };
    }

    /**
     * Parses JSON as a list of objects and converts each object to an
     * associative array. Invalid JSON or a non-list sets lastError and returns null.
     *
     * @return list<array<string, mixed>>|null
     */
    private function decodeJson(string $raw): ?array {
        $data = json_decode($raw);
        if (json_last_error() !== JSON_ERROR_NONE || !$this->isJsonObjectList($data)) {
            $this->lastError = 'FileSourceAdapter: invalid JSON or non-list of objects: ' . $this->path;
            $this->throwException($this->lastError, self::ERR_INVALID_JSON);
            return null;
        }
        $rows = [];
        foreach ($data as $row) {
            $rows[] = json_decode(json_encode($row), true);
        }
        return $rows;
    }

    /**
     * Encodes rows as a JSON array of objects. Returns null and sets lastError
     * when json_encode fails.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function encodeJson(array $rows): ?string {
        $objects = array_map(fn(array $row): object => (object) $row, $rows);
        $json = json_encode($objects, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $this->lastError = 'FileSourceAdapter: cannot encode JSON: ' . $this->path;
            $this->throwException($this->lastError, self::ERR_ENCODE_JSON);
            return null;
        }
        return $json;
    }

    /**
     * Parses CSV with a header row. A UTF-8 BOM is stripped; blank content
     * yields []. Missing header or a failed temp stream sets lastError and returns null.
     * JSON-looking cells are decoded to arrays.
     *
     * @return list<array<string, mixed>>|null
     */
    private function decodeCsv(string $raw): ?array {
        if (str_starts_with($raw, self::UTF8_BOM)) {
            $raw = substr($raw, strlen(self::UTF8_BOM));
        }
        if (trim($raw) === '') {
            return [];
        }
        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            $this->lastError = 'FileSourceAdapter: invalid CSV or missing header: ' . $this->path;
            $this->throwException($this->lastError, self::ERR_INVALID_CSV);
            return null;
        }
        fwrite($fh, $raw);
        rewind($fh);
        $header = fgetcsv($fh, null, ',', '"', '');
        if ($header === false || $header === [null] || $header === []) {
            fclose($fh);
            $this->lastError = 'FileSourceAdapter: invalid CSV or missing header: ' . $this->path;
            $this->throwException($this->lastError, self::ERR_INVALID_CSV);
            return null;
        }
        $rows = [];
        while (($line = fgetcsv($fh, null, ',', '"', '')) !== false) {
            if ($line === [null]) {
                continue;
            }
            $row = [];
            foreach ($header as $i => $key) {
                $name = is_string($key) ? $key : (string) $key;
                if ($name === '') {
                    continue;
                }
                $cell = $line[$i] ?? '';
                $row[$name] = $this->csvValueFromCell($cell === null ? '' : (string) $cell);
            }
            $rows[] = $row;
        }
        fclose($fh);
        return $rows;
    }

    /**
     * Writes a UTF-8 BOM, a header of all keys seen in $rows, then one line per
     * row. Arrays and objects become JSON cells. Returns null on encode failure.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function encodeCsv(array $rows): ?string {
        $headers = [];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $key) {
                $name = (string) $key;
                if (!in_array($name, $headers, true)) {
                    $headers[] = $name;
                }
            }
        }
        $fh = fopen('php://temp', 'r+');
        if ($fh === false) {
            $this->lastError = 'FileSourceAdapter: cannot encode CSV: ' . $this->path;
            $this->throwException($this->lastError, self::ERR_ENCODE_CSV);
            return null;
        }
        fwrite($fh, self::UTF8_BOM);
        if ($headers !== []) {
            fputcsv($fh, $headers, ',', '"', '');
            foreach ($rows as $row) {
                $line = [];
                foreach ($headers as $name) {
                    if (!array_key_exists($name, $row)) {
                        $line[] = '';
                        continue;
                    }
                    $cell = $this->csvCellFromValue($row[$name]);
                    if ($cell === null) {
                        fclose($fh);
                        return null;
                    }
                    $line[] = $cell;
                }
                fputcsv($fh, $line, ',', '"', '');
            }
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);
        if ($csv === false) {
            $this->lastError = 'FileSourceAdapter: cannot encode CSV: ' . $this->path;
            $this->throwException($this->lastError, self::ERR_ENCODE_CSV);
            return null;
        }
        return $csv;
    }

    /**
     * Converts a PHP value to a CSV cell: null becomes empty, bool becomes 0/1,
     * arrays/objects become JSON, scalars become strings. Returns null if JSON encode fails.
     */
    private function csvCellFromValue(mixed $value): ?string {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_array($value) || is_object($value)) {
            $json = json_encode($value, JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                $this->lastError = 'FileSourceAdapter: cannot encode CSV: ' . $this->path;
                $this->throwException($this->lastError, self::ERR_ENCODE_CSV);
                return null;
            }
            return $json;
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        return '';
    }

    /**
     * Restores a CSV cell: empty stays empty string; a JSON array is decoded;
     * everything else stays a string.
     */
    private function csvValueFromCell(string $cell): mixed {
        if ($cell === '') {
            return '';
        }
        $decoded = json_decode($cell, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }
        return $cell;
    }

    /**
     * Returns true when $data is a list whose every element is an object
     * (the shape json_decode produces without assoc mode).
     */
    private function isJsonObjectList(mixed $data): bool {
        if (!is_array($data) || !array_is_list($data)) {
            return false;
        }
        foreach ($data as $row) {
            if (!is_object($row)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Unserializes $raw into a list of associative arrays. Classes are not
     * allowed. Invalid payload sets lastError and returns null.
     *
     * @return list<array<string, mixed>>|null
     */
    private function decodeSerialize(string $raw): ?array {
        $data = @unserialize($raw, ['allowed_classes' => false]);
        if (!$this->isAssocRowList($data)) {
            $this->lastError = 'FileSourceAdapter: invalid serialized payload: ' . $this->path;
            $this->throwException($this->lastError, self::ERR_INVALID_SERIALIZED);
            return null;
        }
        return $data;
    }

    /**
     * Serializes the row list to a PHP serialize() string.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function encodeSerialize(array $rows): string {
        return serialize($rows);
    }

    /**
     * Returns true when $data is a list whose every element is an array.
     */
    private function isAssocRowList(mixed $data): bool {
        if (!is_array($data) || !array_is_list($data)) {
            return false;
        }
        foreach ($data as $row) {
            if (!is_array($row)) {
                return false;
            }
        }
        return true;
    }
}
