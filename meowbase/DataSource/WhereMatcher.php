<?php
/**
 * WhereMatcher.php - In-memory Medoo-subset where filter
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

    private function like(string $actual, string $pattern): bool {
        $regex = '/^' . str_replace(['%', '_'], ['.*', '.'], preg_quote($pattern, '/')) . '$/u';
        return preg_match($regex, $actual) === 1;
    }

    /**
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
     * @param list<array<string, mixed>> $rows
     */
    private function applyLimit(array $rows, mixed $limit): array {
        if (is_array($limit) && count($limit) >= 2) {
            return array_slice($rows, (int) $limit[0], (int) $limit[1]);
        }
        return array_slice($rows, 0, (int) $limit);
    }
}
