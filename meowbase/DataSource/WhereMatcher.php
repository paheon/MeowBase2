<?php
/**
 * WhereMatcher.php - In-memory Medoo-subset where filter
 *
 * filter() keeps rows that match $where, then applies ORDER and LIMIT when
 * those keys are present. AND is the default. OR and comparison operators are
 * nested arrays. Used by adapters that cannot push the filter into SQL.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\DataSource
 */
namespace Paheon\MeowBase2\DataSource;

class WhereMatcher {

    private const RESERVED = ['AND', 'OR', 'ORDER', 'LIMIT', 'GROUP', 'HAVING', 'MATCH'];

    /**
     * Keeps rows that match $where, then applies ORDER and LIMIT when present.
     * GROUP, HAVING, and MATCH keys are stripped and ignored. A null $where matches every row.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed>|null $where
     * @return list<array<string, mixed>>
     */
    public function filter(array $rows, ?array $where): array {
        $where = $where ?? [];
        $order = $where['ORDER'] ?? null;
        $limit = $where['LIMIT'] ?? null;
        unset($where['ORDER'], $where['LIMIT'], $where['GROUP'], $where['HAVING'], $where['MATCH']);

        $matched = [];
        foreach ($rows as $row) {
            if ($this->matchRow($row, $where)) {
                $matched[] = $row;
            }
        }
        if ($order !== null) {
            $matched = $this->applyOrder($matched, $order);
        }
        if ($limit !== null) {
            $matched = $this->applyLimit($matched, $limit);
        }
        return array_values($matched);
    }

    /**
     * Returns true when $row satisfies every clause in $where. Nested AND/OR
     * arrays and integer-keyed sub-arrays are evaluated recursively. An empty
     * $where matches every row.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $where
     */
    private function matchRow(array $row, array $where): bool {
        if ($where === []) {
            return true;
        }
        if (isset($where['AND']) && is_array($where['AND'])) {
            if (!$this->matchRow($row, $where['AND'])) {
                return false;
            }
            unset($where['AND']);
        }
        if (isset($where['OR']) && is_array($where['OR'])) {
            if (!$this->matchOr($row, $where['OR'])) {
                return false;
            }
            unset($where['OR']);
        }
        foreach ($where as $key => $value) {
            if (in_array((string) $key, self::RESERVED, true)) {
                continue;
            }
            if (is_int($key) && is_array($value)) {
                if (!$this->matchRow($row, $value)) {
                    return false;
                }
                continue;
            }
            if (!$this->matchClause($row, (string) $key, $value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns true when $row matches at least one clause in an OR group.
     * Integer-keyed values are treated as nested where arrays.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $or
     */
    private function matchOr(array $row, array $or): bool {
        foreach ($or as $key => $value) {
            if (is_int($key) && is_array($value)) {
                if ($this->matchRow($row, $value)) {
                    return true;
                }
                continue;
            }
            if ($this->matchRow($row, [$key => $value])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Compares one field using Medoo-style operators: =, >, <, >=, <=, !, ~, IN.
     * An unknown operator in brackets fails the clause. Missing fields compare as null.
     *
     * @param array<string, mixed> $row
     */
    private function matchClause(array $row, string $key, mixed $value): bool {
        $field = $key;
        $op = '=';
        if (preg_match('/^(.+)\[(.+)\]$/', $key, $m) === 1) {
            $op = $m[2];
            if (!in_array($op, ['>', '<', '>=', '<=', '!', '~', 'IN'], true)) {
                return false;
            }
            $field = $m[1];
        }
        $actual = $row[$field] ?? null;
        return match ($op) {
            '=' => $actual == $value,
            '>' => $actual > $value,
            '<' => $actual < $value,
            '>=' => $actual >= $value,
            '<=' => $actual <= $value,
            '!' => $actual != $value,
            '~' => $this->like((string) $actual, (string) $value),
            'IN' => is_array($value) && in_array($actual, $value, false),
            default => false,
        };
    }

    /**
     * SQL-like match: % becomes .* and _ becomes a single character, then the
     * whole string must match. Other regex characters in $pattern are escaped.
     */
    private function like(string $actual, string $pattern): bool {
        $regex = '/^' . str_replace(['%', '_'], ['.*', '.'], preg_quote($pattern, '/')) . '$/u';
        return preg_match($regex, $actual) === 1;
    }

    /**
     * Sorts $rows by ORDER. A string is one ascending field; an array may map
     * field => ASC|DESC. Missing values sort as null. Non-string, non-array ORDER is ignored.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function applyOrder(array $rows, mixed $order): array {
        $spec = is_string($order) ? [$order => 'ASC'] : (is_array($order) ? $order : []);
        usort($rows, static function (array $a, array $b) use ($spec): int {
            foreach ($spec as $field => $dir) {
                $cmp = ($a[$field] ?? null) <=> ($b[$field] ?? null);
                if ($cmp !== 0) {
                    return strtoupper((string) $dir) === 'DESC' ? -$cmp : $cmp;
                }
            }
            return 0;
        });
        return $rows;
    }

    /**
     * Slices $rows by LIMIT. A two-element array is [offset, count]; otherwise
     * $limit is a maximum row count from the start.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function applyLimit(array $rows, mixed $limit): array {
        if (is_array($limit) && count($limit) >= 2) {
            return array_slice($rows, (int) $limit[0], (int) $limit[1]);
        }
        return array_slice($rows, 0, (int) $limit);
    }
}
