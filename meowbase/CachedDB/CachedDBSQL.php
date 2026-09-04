<?php
/**
 * CachedDBSQL.php - CachedDB engine backed by Medoo SQL
 *
 * Implements CachedDBInterface over MySQL or PostgreSQL (Medoo). Cache-aside
 * reads; mutations with autoClear invalidate table tags. Exposes SQL errors for
 * UserCtrlTrait. Connection settings come from CachedDBFactory / Config.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\CachedDB
 */
namespace Paheon\MeowBase2\CachedDB;

use Medoo\Medoo;
use Medoo\Raw;
use PDOStatement;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\CachedDB\CachedDBInterface;
use Paheon\MeowBase2\Cache\Cache;
use Paheon\MeowBase2\SysLog\SysLog;

class CachedDBSQL implements CachedDBInterface {

    use PropertyCtrl;

    // Object //
    protected   Medoo   $db;                            // Database Object
    protected   Cache   $cache;                         // Cache Object
    protected   SysLog  $log;                           // Log Object
	
	// Log //
    public      bool    $enableCache    = true;         // Enable flag for Cache    
    public      bool    $enableLog      = false;        // Enable flag for Log
	public		bool	$enableTrace	= false;		// Enable trace query data and cache key

    // Constructor //
    function __construct(Medoo $db, Cache $cache, SysLog $log) {
        $this->db       = $db;
        $this->cache    = $cache;
        $this->log      = $log;
    }

    // Get SQL error message from PDO //
    public function getSQLError(): ?array {
        if (isset($this->db->pdo) && $this->db->pdo instanceof \PDO) {
            $errorInfo = $this->db->pdo->errorInfo();
            $error = [];
            if ($errorInfo) {
                $error['SQLSTATE'] = $errorInfo[0] ?? '';
                $error['code'] = $errorInfo[1] ?? '';
                $error['message'] = $errorInfo[2] ?? '';
            }
            return $error;
        }
        return null;
    }

    // Append SQL error message to lastError if exists //
    protected function appendSQLError(string &$errorMessage): void {
        $sqlError = $this->getSQLError();
        if ($sqlError) {
            $errorMessage .= " [SQL Error(".(($sqlError['SQLSTATE'] ? $sqlError['SQLSTATE'].' - ' : '').$sqlError['code'])."): ".$sqlError['message']."]";
        }
    }

    // Rebuild parameters for Medoo methods //
    protected function buildQueryParams(string $table, string|array|null $join, string|array|null $columns, ?array $where = null): array {
        $args['table'] = $table;
        if ($where !== null) {
            $args['join'] = $join;
            $args['columns'] = $columns;
            $args['where'] = $where;
        } else if ($columns !== null) {
            $args['columns'] = $join;
            $args['where'] = $columns;
        } else if ($join !== null) {
            $args['columns'] = $join;
        }    
        return $args;
    }
    
    // Extract join tables //
    protected function buildTableTags(string $type, string $table, ?array $join, ?array $tags):array {
        if (is_null($tags)) $tags = [];
        if (!in_array("SQL".trim($type), $tags))              $tags[] = "SQL".$type;
        if (!in_array("SQLTbl-".trim($table), $tags))   $tags[] = "SQLTbl-".trim($table);
        if (!is_null($join)) {
            $re = '/^\s*\[[^\]]*\]\s*([^\s]+)/i';
            $tableList = array_keys($join);
            foreach($tableList as $tableName) {
                preg_match($re, $tableName, $matches);
                if (count($matches)> 0 && isset($matches[1])) {
                    $tagTable = trim($matches[1]);
                    if (!in_array("SQLTbl-".$tagTable, $tags)) $tags[] = "SQLTbl-".$tagTable;
                }
            }
        }
        return $tags;
    }


    // Delete cache //
    public function delQueryCache():?bool {
        return $this->cache->delItemByTag(["SQLSel", "SQLGet", "SQLHas", "SQLCnt", "SQLAvg", "SQLMax", "SQLMin", "SQLSum"]);
    }
    public function delTableCache(string $table):?bool {
        return $this->cache->delItemByTag(["SQLTbl-".$table]);
    }
    public function delTagCache(string $tag):?bool {
        return $this->cache->delItemByTag($tag);
    }

    // Generate cache key by SQL query //
    public function getCacheKey(string $method, string $table, string|array|null $join = null, string|array|null $columns = null, ?array $where = null): string {
        // Build parameters //
        $params = $this->buildQueryParams($table, $join, $columns, $where);
        $join = $params['join'] ?? "";
        if (is_array($join)) $join = json_encode($join);
        $columns = $params['columns'] ?? "";
        if (is_array($columns)) $columns = json_encode($columns);
        $where = $params['where'] ?? "";
        if (is_array($where)) $where = json_encode($where);

        // Build cache key //
        $sep  = ".";
        $key  = urlencode($method . $sep . $table . $sep . $join . $sep . $columns . $sep . $where);
        
        // log cache key //
        if ($this->enableLog && $this->enableTrace) $this->log->sysLogContext(__METHOD__." - Cache key: $key", $params);

        return $key;
    }

    /////////////////////////////
    // Cachable SQL Statements //
    /////////////////////////////

    // Cached select statement //
    public function select(string $table, array|string|null $join, array|string|callable|null $columns = null, array|callable|null $where = null, ?callable $fetchFunc = null, ?array $extraTags = null, ?int $expire = null): ?array {
        // Generate cache key //
        $key = $this->getCacheKey("Sel", $table, $join, is_array($columns) || is_string($columns) ? $columns : null, is_array($where) ? $where : null);

        // Check if cache is hit //
        $skipCache = is_callable($fetchFunc) || is_callable($columns) || is_callable($where);
        if ($this->enableCache && $this->cache->isHit($key) && !$skipCache) {
            // Cache hit, get data //
            $data = $this->cache->get();
            if ($this->enableLog) $this->log->sysLogContext(__METHOD__." - Cache Hit!", $this->enableTrace ? $data : null);
        } else {
            // Cache miss, load data //
            if ($join === null) {
                $data = $this->db->select($table, $columns, $where, $fetchFunc);
            } elseif ($where === null && is_array($columns)) {
                $data = $this->db->select($table, $join, $columns, null, $fetchFunc);
            } else {
                $data = $this->db->select($table, $join, $columns, $where, $fetchFunc);
            }
            if ($this->enableLog) $this->log->sysLogContext(__METHOD__." - Cache Miss! Run SQL Statement: ".$this->db->last(), $this->enableTrace ? [ "data" => $data ] : null);

            // Add data to cache //
            $this->cache->set($data);

            // Set tags //
            $tags = $this->buildTableTags("Sel", $table, is_array($join) ? $join : null, $extraTags);
            $this->cache->tag($tags);

            // Set expire time //
            $this->cache->expiresAfter($expire ??Cache::DEF_LIFETIME);

            // Save data to cache //
            if ($this->cache->save()) {
                if ($this->enableLog) $this->log->sysLog(__METHOD__." - Data is successfully saved to cache!");
            } else {
                if ($this->enableLog) $this->log->sysLog(__METHOD__." - Fail to save data to cache!");
            }
        }
        return $data;
    }

    // Cached get statement //
    public function get(string $table, $join = null, $columns = null, $where = null, ?array $extraTags = null, ?int $expire = null): ?array {
        // Generate cache key //
        $key = $this->getCacheKey("Get", $table, $join, $columns, $where);

        // Check if cache is hit //
        if ($this->enableCache && $this->cache->isHit($key)) {
            // Cache hit, get data //
            $data = $this->cache->get();
            if ($this->enableLog) $this->log->sysLogContext(__METHOD__." - Cache Hit!", $this->enableTrace ? $data : null);
        } else {
            // Cache miss, load data //
            if ($join === null) {
                $data = $this->db->get($table, $columns, $where);
            } elseif ($where === null && is_array($columns)) {
                $data = $this->db->get($table, $join, $columns);
            } else {
                $data = $this->db->get($table, $join, $columns, $where);
            }
            if ($this->enableLog) $this->log->sysLogContext(__METHOD__." - Cache Miss! Run SQL Statement: ".$this->db->last(), $this->enableTrace ? [ "data" => $data ] : null);

            // Add data to cache //
            $this->cache->set($data);

            // Set tags //
            $tags = $this->buildTableTags("Get", $table, is_array($join) ? $join : null, $extraTags);
            $this->cache->tag($tags);

            // Set expire time //
            $this->cache->expiresAfter($expire ??Cache::DEF_LIFETIME);

            // Save data to cache //
            if ($this->cache->save()) {    
                if ($this->enableLog) $this->log->sysLog(__METHOD__." - Data is successfully saved to cache!");
            } else {
                if ($this->enableLog) $this->log->sysLog(__METHOD__." - Fail to save data to cache!");
            }
        }
        return $data;
    }

    public function has(string $table, array|string|null $join = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): bool {
        // Generate cache key //
        $key = $this->getCacheKey("Has", $table, $join, $where);

        // Check if cache is hit //
        if ($this->enableCache && $this->cache->isHit($key)) {
            // Cache hit, get data //
            $data = $this->cache->get();
            if ($this->enableLog) $this->log->sysLogContext(__METHOD__." - Cache Hit!", $this->enableTrace ? $data : null);
        } else {
            // Cache miss, load data //
            if ($join === null) {
                $data = $this->db->has($table, $where);
            } elseif ($where === null && is_array($join)) {
                $data = $this->db->has($table, $join);
            } else {
                $data = $this->db->has($table, $join, $where);
            }
            if ($this->enableLog) $this->log->sysLogContext(__METHOD__." - Cache Miss! Run SQL Statement: ".$this->db->last(), $this->enableTrace ? [ "data" => $data ? "true" : "false" ] : null);

            // Add data to cache //
            $this->cache->set($data);

            // Set tags //
            $tags = $this->buildTableTags("Has", $table, is_array($join) ? $join : null, $extraTags);
            $this->cache->tag($tags);

            // Set expire time //
            $this->cache->expiresAfter($expire ??Cache::DEF_LIFETIME);

            // Save data to cache //
            if ($this->cache->save()) {
                if ($this->enableLog) $this->log->sysLog(__METHOD__." - Data is successfully saved to cache!");
            } else {
                if ($this->enableLog) $this->log->sysLog(__METHOD__." - Fail to save data to cache!");
            }
        }

        return $data;
    }

    // Cached value of count, avg, max, min, sum //
    protected function calc(string $type, string $table, array|string|null $join = null, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): int|string|null {
        // check value type //
        $typeList = ["count" => "Cnt", "avg" => "Avg", "max" => "Max", "min" => "Min", "sum" => "Sum"];
        if (!isset($typeList[$type])) {
            if ($this->enableLog) $this->log->sysLog(__METHOD__." - Invalid value type '$type'!");
            return null;
        }
        
        // Generate cache key //
        $type = $typeList[$type];
        $key = $this->getCacheKey($type, $table, $join, $columns, $where);

        // Check if cache is hit //
        if ($this->enableCache && $this->cache->isHit($key)) {
            // Cache hit, get data //
            $data = $this->cache->get();
            if ($this->enableLog) $this->log->sysLogContext(__METHOD__." - Cache Hit!", $this->enableTrace ? $data : null);
        } else {
            // Cache miss, load data //
            $data = match($type) {
                "Cnt" => $this->db->count($table, $join, $columns, $where),
                "Avg" => $this->db->avg($table, $join, $columns, $where),
                "Max" => $this->db->max($table, $join, $columns, $where),
                "Min" => $this->db->min($table, $join, $columns, $where),
                "Sum" => $this->db->sum($table, $join, $columns, $where),
            };
            
            if ($this->enableLog) $this->log->sysLogContext(__METHOD__." - Cache Miss! Run SQL Statement: ".$this->db->last(), $this->enableTrace ? [ "data" => $data ] : null);

            // Set tags //
            $tags = $this->buildTableTags($type, $table, is_array($join) ? $join : null, $extraTags);
            $this->cache->tag($tags);

            // Set expire time //
            $this->cache->expiresAfter($expire ??Cache::DEF_LIFETIME);

            // Save data to cache //
            if ($this->cache->save()) {
                if ($this->enableLog) $this->log->sysLog(__METHOD__." - Data is successfully saved to cache!");
            } else {
                if ($this->enableLog) $this->log->sysLog(__METHOD__." - Fail to save data to cache!");
            }
        }

        return $data;
    }

    // Count with log //
    public function count(string $table, array|string|null $join = null, array|string|null $column = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?int {
        return $this->calc("count", $table, $join, $column, $where, $extraTags, $expire);
    }

    // Avg with log //
    public function avg(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string {
        return $this->calc("avg", $table, $join, $columns, $where, $extraTags, $expire);
    }

    // Max with log //
    public function max(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string {
        return $this->calc("max", $table, $join, $columns, $where, $extraTags, $expire);
    }

    // Min with log //
    public function min(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string {
        return $this->calc("min", $table, $join, $columns, $where, $extraTags, $expire);
    }

    // Sum with log //
    public function sum(string $table, array|string|null $join, array|string|null $columns = null, ?array $where = null, ?array $extraTags = null, ?int $expire = null): ?string {
        return $this->calc("sum", $table, $join, $columns, $where, $extraTags, $expire);
    }

    /////////////////////////////////
    // Non-cachable SQL Statements //
    /////////////////////////////////

    // Insert statement with log //
    public function insert(string $table, array $values, ?string $primaryKey = null, ?int &$rowInsert = null, bool $autoClear = true): ?PDOStatement {
        
        // Execut Insert Statement //
        $result = $this->db->insert($table, $values, $primaryKey);
        $rowCount = 0;
        if (!is_null($result)) 		$rowCount = $result->rowCount();
		if (!is_null($rowInsert))	$rowInsert = $rowCount;

		// Auto clear cache //
		if ($rowCount > 0 && $autoClear) {
			$this->delTableCache($table);
            $this->log->sysLog(__METHOD__." - Clear cache for table: ".$table);
		}

		// Log Action //
        if ($this->enableLog) {
            $this->log->sysLog(__METHOD__." - Run SQL statement: ".$this->db->last()."\n".$rowCount." row(s) inserted.");
        }
        return $result;
    }

    // Update statement with log //
    public function update(string $table, array $data, ?array $where = null, ?int &$rowUpdate = null, bool $autoClear = true): ?PDOStatement {

        // Execut Update Statement //
        $result = $this->db->update($table, $data, $where);
        $rowCount = 0;
        if (!is_null($result)) 		$rowCount = $result->rowCount();
		if (!is_null($rowUpdate))	$rowUpdate = $rowCount;

		// Auto clear cache //
		if ($rowCount > 0 && $autoClear) {
			$this->delTableCache($table);
            $this->log->sysLog(__METHOD__." - Clear cache for table: ".$table);
		}

        // Log Action //
        if ($this->enableLog) {
            $this->log->sysLog(__METHOD__." - Run SQL statement: ".$this->db->last()."\n".$rowCount." row(s) updated.");
        }
        return $result;
    }

    // Delete statement with log //
    public function delete(string $table, mixed $where, ?int &$rowDelete = null, bool $autoClear = true): ?PDOStatement {

        // Execut Delete Statement //
        $result = $this->db->delete($table, $where);
        $rowCount = 0;
        if (!is_null($result)) 		$rowCount = $result->rowCount();
		if (!is_null($rowDelete)) 	$rowDelete = $rowCount;

		// Auto clear cache //
		if ($rowCount > 0 && $autoClear) {
			$this->delTableCache($table);
            $this->log->sysLog(__METHOD__." - Clear cache for table: ".$table);
		}
		
        // Log Action //
        if ($this->enableLog) {
            $this->log->sysLog(__METHOD__." - Run SQL statement: ".$this->db->last()."\n".$rowCount." row(s) deleted.");
        }
        return $result;
    }

    // Replace statment with log //
    public function replace(string $table, array $columns, $where = null, ?int &$rowReplace = null, bool $autoClear = true): ?PDOStatement {

        // Execut Replace Statement //
        $result = $this->db->replace($table, $columns, $where);
        $rowCount = 0;
        if (!is_null($result)) 		$rowCount = $result->rowCount();
		if (!is_null($rowReplace)) 	$rowReplace = $rowCount;

		// Auto clear cache //
		if ($rowCount > 0 && $autoClear) {
			$this->delTableCache($table);
            $this->log->sysLog(__METHOD__." - Clear cache for table: ".$table);
		}

        // Log Action //
        if ($this->enableLog) {
            $this->log->sysLog(__METHOD__." - Run SQL statement: ".$this->db->last()."\n".$rowCount." row(s) replaced.");
        }
        return $result;
    }

    // Create table with log //
    public function create(string $table, array $columns, array|string|null $options = null): ?PDOStatement  {

        // Execut Create Statement //
        $result = $this->db->create($table, $columns, $options);
        $rowCount = (!is_null($result)) ? $result->rowCount() : 0;

		// Log Action //
        if ($this->enableLog) {
            $this->log->sysLog(__METHOD__." - Create Table Statement: ".$this->db->last()."\n".$rowCount." row(s) created.");
        }
        return $result;
    }

    // Drop table with log //
    public function drop(string $table,bool $autoClear = true): ?PDOStatement {

        // Execut Create Statement //
        $result = $this->db->drop($table);
        $rowCount = (!is_null($result)) ? $result->rowCount() : 0;

        // Clear cache //
        if ($rowCount > 0 && $autoClear) {
			$this->delTableCache($table);
            $this->log->sysLog(__METHOD__." - Clear cache for table: ".$table);
		}

		// Log Action //
        if ($this->enableLog) $this->log->sysLog(__METHOD__." - Run SQL statement: ".$this->db->last()."\n".$rowCount." row(s) dropped." );
        return $result;
    }

	public function query(string $statement, array $map = [], ?array &$data = null): ?PDOStatement {
		$result = $this->db->query($statement, $map);
        $rowCount = 0;
		if (!is_null($result)) {
            $rowCount = $result->rowCount();
            if (!is_null($data)) {
                $data = $result->fetchAll();
            }
		}        
		if ($this->enableLog) $this->log->sysLogContext(__METHOD__." - Run SQL statement: ".$this->db->last()."\n".$rowCount." row(s) queried." , ($this->enableTrace && !is_null($data)) ? $data : null);
		return $result;
	}

   // Rand with log //
   public function rand(string $table, array|string|null $join = null, array|string|null $columns = null, ?array $where = null): array {
        $result = $this->db->rand($table, $join, $columns, $where);
        $rowCount = (!is_null($result)) ? count($result) : 0;
		if ($this->enableLog) $this->log->sysLogContext(__METHOD__." - Run SQL statement: ".$this->db->last()."\n".$rowCount." row(s) queried." , ($this->enableTrace && is_array($result) ? $result : null));
        return $result;
    }

    // Get last inserted ID //
    public function id(?string $name = null): ?string {
        return $this->db->id($name);
    }

    ///////////////////
    // Medoo Wrapper //
    ///////////////////

    public static function raw(string $string, array $map = []): Raw {
        $raw = new Raw();

        $raw->map = $map;
        $raw->value = $string;

        return $raw;
    }

    public function quote(string $string): string {
        return $this->db->quote($string);
    }

    public function action(callable $actions): void {
        if (is_callable($actions)) {
            $this->db->pdo->beginTransaction();

            try {
                $result = $actions($this);

                if ($result === false) {
                    $this->db->pdo->rollBack();
                } else {
                    $this->db->pdo->commit();
                }
            } catch (\Exception $e) {
                $this->db->pdo->rollBack();
                throw $e;
            }
        }
    }

    

}
