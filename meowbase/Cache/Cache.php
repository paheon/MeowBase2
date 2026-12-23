<?php
/**
 * Cache.php - Tag-aware cache façade over Symfony adapters
 *
 * Active-record style API on a TagAwareAdapter (files, array, Memcached, Redis).
 * Keys are sanitized; entries are tagged with siteID so environments stay isolated.
 * findItem() loads the current item; set(), tag(), expiresAfter(), and save() mutate
 * it. delItemByTag() invalidates groups (used by CachedDB table tags and
 * MeowBase::clearAllCache()).
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Cache
 */
namespace Paheon\MeowBase2\Cache;

use Paheon\MeowBase2\Trait\PropertyCtrl;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\CacheItem;

class Cache {

	use PropertyCtrl;
	 
    public const DEF_LIFETIME	= 86400;					// Cache lift time = 1 day (in seconds)
	public const DEF_MAX_LIFETIME = 0;						// Cache max life time = 0 (no max life time, forever)

    public const ADAPTER_FILES     = 'files';
    public const ADAPTER_ARRAY     = 'array';
    public const ADAPTER_MEMCACHED = 'memcached';
    public const ADAPTER_REDIS     = 'redis';
	
    // Cache Config //
    protected   array   $config;

    // Cache pool and item objects //
    protected   ?TagAwareAdapter	$pool 	= null;			// Cache Pool object
	protected	?CacheItem			$item	= null;			// Cache Item object

    // Cache parameters //
	protected	string		$adpater	= "files";			// Filesystem adapter
    public      bool    	$enable     = true;         	// Cache enable
	
    // Constructor //
    /**
     * Stores cache config, the TagAwareAdapter pool, adapter name, and enable flag.
     * The current CacheItem starts unset until findItem() or isHit().
     */
    public function __construct(
        array $cacheConfig,
        ?TagAwareAdapter $pool,
        string $adpater,
        bool $enable,
    ) {
		$this->denyWrite = array_merge($this->denyWrite, [ 'config', 'pool', 'item', 'adpater' ]);

        $this->config = $cacheConfig;
        $this->pool = $pool;
        $this->adpater = $adpater;
        $this->enable = $enable;
    }

    // Getter //
    /**
     * Returns the siteID from cache config, used to isolate keys and tags.
     */
    public function getSiteID():string {
        return $this->config['siteID'];
    }

    /**
     * Returns the adapter name this Cache was constructed with (files, array, memcached, redis).
     */
    public function getAdapter(): string {
        return $this->adpater;
    }

	/**
	 * Returns the current cache item key, or null when no item is loaded.
	 */
	public function getKey():?string {
		if (is_null($this->item)) return null;
		return $this->item->getKey();
	}
	/**
	 * Returns metadata for the current cache item, or null when no item is loaded.
	 */
	public function getMetadata():?array {
		if (is_null($this->item)) return null;
		return $this->item->getMetadata();
	}

    // Clear cache //
    /**
     * Clears the whole cache pool. When $prune is true, expired filesystem entries are also pruned.
     */
    public function clear(bool $prune = true): void {
        if (is_object($this->pool))  { 
			$this->pool->clear();
			if ($prune) {
			    $this->pool->prune();
			}
		}
    }
    
    // Clear site cache //
	/**
	 * Invalidates every cache entry tagged with this siteID.
	 */
	public function clearSite(bool $prune = true):?bool {
	    return $this->delItemByTag($this->config["siteID"], $prune);
	}

    // Safe Key //
    /**
     * Hashes siteID plus $key into an md5 cache key. Arrays and objects are JSON-encoded.
     * Null, resources, or failed JSON encoding return null.
     */
    public function safeKey(mixed $key):?string {
		if (is_null($key) || is_resource($key)) {
			return null;
		} 
		if (is_array($key) || is_object($key)) {
			$key = json_encode($key);
			if ($key === false) return null;
		} 
        return md5($this->config['siteID'].$key);
    }
	
    /**
     * Hashes one tag or each tag in an array via safeKey(). Returns null if any tag cannot be hashed.
     */
    public function safeTag(mixed $tag):mixed {
		if (is_array($tag)) {
			$newTag = [];
			foreach($tag as $idx => $value) {
				$safeTag = $this->safeKey($value);
				if (!is_null($safeTag)) {
					$newTag[$idx] =  $safeTag;
				} else {
					return null;
				}
			}
		} else {
			$newTag = $this->safeKey($tag);
		}
        return $newTag;
    }

	// Get cache item by key //
	/**
	 * Loads the cache item for a raw key (hashed with safeKey) and stores it as the current item.
	 * Returns null when cache is disabled, the pool is missing, or the key is invalid.
	 */
	public function findItem(mixed $key):?CacheItem {
        if (!$this->enable || !is_object($this->pool)) return null;
		$key = $this->safeKey($key);	
		if (is_null($key)) return null;
		$this->item = $this->pool->getItem($key);				
		return $this->item;
	}
	/**
	 * Loads the cache item for an already-hashed key and stores it as the current item.
	 * Returns null when cache is disabled, the pool is missing, or $key is empty.
	 */
	public function findItemBySafeKey(string $key):?CacheItem {
        if (!$this->enable || !is_object($this->pool) || $key == "") return null;
		$this->item = $this->pool->getItem($key);				
		return $this->item;
	}

	// Delete cache item //
	/**
	 * Deletes one cache item. A null $key deletes the current item's key.
	 * Returns the pool delete result, or null when cache is disabled.
	 */
	public function delItem(mixed $key = null, bool $prune = false):?bool {
        if (!$this->enable || !is_object($this->pool)) return null;
        $result = null;
		if (is_null($key)) {
			$key = $this->getKey();
			if (!is_null($key)) {
			    $result = $this->pool->deleteItem($key);
			}    
		} else {
			$key = $this->safeKey($key);
			$result = $this->pool->deleteItem($key);
		}
	    if ($prune) {
			$this->pool->prune();
	    }
        return $result;
	}

	// Delete cache item by tags //
	/**
	 * Invalidates items matching hashed $tags (string or list). Returns the pool
	 * result, or null when cache is disabled or tags cannot be hashed.
	 */
	public function delItemByTag(mixed $tags, bool $prune = false):?bool {
        if (!$this->enable || !is_object($this->pool)) return null;
		$result = null;
		$tags = $this->safeTag($tags);
		if (!is_null($tags)) {
			if (!is_array($tags)) $tags = [ $tags ];
			$result = $this->pool->invalidateTags($tags);
		}
	    if ($prune) {
			$this->pool->prune();
	    }
		return $result;
	}
	
	// Check cache hit //
    /**
     * Loads $key via findItem() and returns whether it is a hit.
     * Returns null when cache is disabled, the pool is missing, or $key is null.
     */
    public function isHit(mixed $key = null):?bool {
        if (!$this->enable || !is_object($this->pool) || is_null($key)) return null;
		
		// Auto find item by key //
		$this->findItem($key);
		
		if (is_null($this->item)) { return null; }
	
		return $this->item->isHit();
	}
	
    /**
     * Loads an already-hashed key and returns whether it is a hit, or null when unavailable.
     */
    public function isHitBySafeKey(string $key):?bool {
        if (!$this->enable || !is_object($this->pool) || $key == "") return null;

		// Auto find item by key //
		$this->findItemBySafeKey($key);
		
		if (is_null($this->item)) { return null; }
	
		return $this->item->isHit();
	}
	
    // Get Data //
	/**
	 * Returns the current cache item value, or null when cache is disabled or no item is loaded.
	 */
	public function get():mixed {
        if (!$this->enable || !is_object($this->pool) || !is_object($this->item)) return null;
		return $this->item->get();
	}	

	// Set Data //
    /**
     * Sets the current cache item value when cache is enabled. Does not persist until save().
     */
    public function set(mixed $value):static {
		if ($this->enable && is_object($this->pool) && is_object($this->item)) {
			$this->item->set($value);
		}
        return $this;
    }
	
	// Set Tag //
    /**
     * Tags the current cache item with hashed $tags. Does not persist until save().
     */
    public function tag(mixed $tags):static {
		if ($this->enable && is_object($this->pool) && is_object($this->item)) {
			$tags = $this->safeTag($tags);
			$this->item->tag($tags);
		}
		return $this;
	}
	
	// Set expire time //
	/**
	 * Sets a relative expiry on the current cache item. Does not persist until save().
	 */
	public function expiresAfter(mixed $time):static {	
		if ($this->enable && is_object($this->pool) && is_object($this->item)) {
			$this->item->expiresAfter($time);
		}
		return $this;
	}
    /**
     * Sets an absolute expiry on the current cache item. Does not persist until save().
     */
    public function expiresAt(?\DateTimeInterface $expiration):static {
		if ($this->enable && is_object($this->pool) && is_object($this->item)) {
			$this->item->expiresAt($expiration);
		}
		return $this;
	}

	// Save data to cache //
	/**
	 * Adds the siteID tag and writes the current item to the pool.
	 * $defer queues the write until commit(). Returns false when cache is disabled or no item is loaded.
	 */
	public function save(bool $defer = false):bool {
		$result = false;
		if ($this->enable && is_object($this->pool) && is_object($this->item)) {
		    // Add site tag //
			$tags = $this->safeTag($this->config["siteID"]);
			$this->item->tag($tags);
		    // Save data //
			if ($defer) {
				$result = $this->pool->saveDeferred($this->item);
			} else {
				$result = $this->pool->save($this->item);
			}
		}

		return $result;
	}

	// Commit defered cache data //
	/**
	 * Flushes deferred saves on the pool. Returns false when cache is disabled or the pool is missing.
	 */
	public function commit():bool {
		$result = false;
		if ($this->enable && is_object($this->pool)) {
			$result = $this->pool->commit();
		}
		return $result;
	}

}	
