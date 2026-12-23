<?php
/**
 * DTree.php - In-memory hierarchical tree
 *
 * Nodes hold parent/child links and arbitrary data. Paths use '/' (absolute from
 * root, relative from the current node). Supports insert, move, copy, and
 * serialization with optional HMAC so session/cookie payloads cannot be tampered
 * with unnoticed. Prefer a flat array for lists; use DTree when navigation and
 * ordered traversal matter.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\DTree
 */
namespace Paheon\MeowBase2\DTree;

use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\DTree\DTreeIterator;

// DTree class //
class DTree {

    use PropertyCtrl;
    use ErrorCtrl;


    public const ERR_CHILD_IS_ROOT = 1;
    public const ERR_DUPLICATE = 2;
    public const ERR_NOT_FOUND = 3;
    public const ERR_DEST_EXISTS = 4;
    public const ERR_INVALID_SERIALIZED = 5;
    public const ERR_HASH = 6;
    public const ERR_UNSERIALIZE = 7;
    public const ERR_CREATE_PATH = 8;

    
    protected   ?DTree  $parent;
    protected   mixed   $data;
    protected   string  $name;
    protected   bool    $sort = false;
    protected   array   $children = [];

    // Constructor //
    /**
     * Creates a node with $name, $data, and optional $parent. Marks name and children as write-denied.
     * When both name and parent are set, the node is attached to the parent (replace existing child when $replace is true).
     */
    public function __construct(string $name = "", mixed $data = null, ?DTree $parent = null, bool $replace = true) {
        $this->denyWrite = array_merge($this->denyWrite, [ 'name', 'children' ]);
        // Empty name and null data and parent indicated that this is a root node //
        $this->name = $name;
        $this->data = $data;
        $this->parent = $parent;
        if ($this->name !== "" && $parent) {
            $this->parent->addNode($this, false, $replace);
        }
    }

    // Build node //
    /**
     * Constructs a DTree from $param keys name, data, parent, and replace. Missing keys use empty name, null data, no parent, and replace true.
     */
    public function buildNode(array $param):?DTree {
        $name = $param['name'] ?? "";
        $data = $param['data'] ?? null;
        $parent = ($param['parent'] instanceof DTree) ? $param['parent'] : null;
        $replace = $param['replace'] ?? true;
        return new DTree($name, $data, $parent, $replace);
    }

    // Set node properties //
    /**
     * Overwrites $node name, data, and parent from $param. Missing keys become empty name, null data, and null parent.
     */
    protected function setNode(DTree $node, array $param):void {
        $node->name = $param['name'] ?? "";
        $node->data = $param['data'] ?? null;
        $node->parent = $param['parent'] ?? null;
    }

    // Get node properties //
    /**
     * Returns name and data of $node as an array. Parent and children are omitted.
     */
    protected function getNode(DTree $node):array {
        return [ 'name' => $node->name, 'data' => $node->data ];
    }

    // Add child node //
    /**
     * Attaches $child under this node, keyed by the child's name. Clones the child when $clone is true.
     * Returns false when a child of that name exists and $replace is false. Re-sorts children when sort is enabled.
     */
    public function addNode(DTree $child, bool $clone = false, bool $replace = true):bool {
        $this->lastError = "";
        if (isset($this->children[$child->name])) {
            if (!$replace) {
                $this->lastError = "Child node '{$child->name}' already exists!";
                $this->throwException($this->lastError, self::ERR_DUPLICATE);
                return false;
            }
        }
        if ($clone) {
            $child = clone $child;
        }
        $child->parent = $this;
        $this->children[$child->name] = $child;
        if ($this->sort) {
            $this->sortNode();
        }
        return true;
    }

    // create child node //
    /**
     * Creates a child of this node from $param. Returns null when this node is the root and name is empty, or when the name exists and replace is false.
     */
    public function createNode(array $param):?DTree {
        $this->lastError = "";
        $param['name'] = $param['name'] ?? "";
        $param['replace'] = $param['replace'] ?? true;
        if ($param['name'] == "" && $this->parent === null) {
            $this->lastError = "Child node is root node!";
            $this->throwException($this->lastError, self::ERR_CHILD_IS_ROOT);
            return null;
        }
        if (isset($this->children[$param['name']])) {
            if (!$param['replace']) {
                $this->lastError = "Child node '{$param['name']}' already exists!";
                $this->throwException($this->lastError, self::ERR_DUPLICATE);
                return null;
            }
        }
        $param['data'] = $param['data'] ?? null;
        $param['parent'] = $this;
        $newNode = $this->buildNode($param);
        return $newNode;
    }

    // Create Node by Path // 
    /**
     * Creates or updates the node at $path, making missing intermediate nodes. A leading / starts from the root; otherwise from this node.
     * Supports . and .. segments. Returns the target node, or null on duplicate (when replace is false) or path failure.
     */
    public function createByPath(string $path, array $param):?DTree {
        $this->lastError = "";
        $path = trim($path);
        if (substr($path, 0, 1) === '/') {
            $currNode = $this->getRoot();
            $path = substr($path, 1);
        } else {
            $currNode = $this;
        }
        $pathList = explode('/', $path);
        $lastIdx = count($pathList) - 1;
        $param['data'] = $param['data'] ?? null;
        $param['replace'] = $param['replace'] ?? true;
        foreach ($pathList as $idx =>$name) {
            if ($name === '' || $name === '.') continue;
            if ($name === '..') {
                if (!$currNode->isRoot()) {
                    $currNode = $currNode->parent;
                }                
                continue;
            }
            if (isset($currNode->children[$name])) {
                // has child node //
                if ($idx == $lastIdx) {
                    if ($param['replace']) {
                        $param['parent'] = $currNode;
                        $param['name'] = $name;
                        $this->setNode($currNode->children[$name], $param);
                    } else {
                        $this->lastError = "Child node '{$param['name']}' already exists!";
                        $this->throwException($this->lastError, self::ERR_DUPLICATE);
                        return null;
                    }    
                    return $currNode->children[$name];
                }
                $currNode = $currNode->children[$name];
            } else {
                // Child node not found //
                if ($idx == $lastIdx) {
                    // New child node //
                    $param['parent'] = $currNode;
                    $param['name'] = $name;
                    $newNode = $this->buildNode($param);
                    return $newNode;
                } 
                // Create a new parent node //
                $newNode = $this->buildNode([ 'name' => $name, 'data' => null, 'parent' => $currNode, 'replace' => true ]);
                $currNode = $newNode;
            }
        }
        $this->lastError = "Create node by path '$path' failed!";
        $this->throwException($this->lastError, self::ERR_CREATE_PATH);
        return null;
    }

    // load node from array //
    // $recList = [ 'path' => [ 'data' => 'value1', 'name' => 'value2', ... ], 'path2' => [ 'data' => 'value3', 'name' => 'value4', ... ], ... ]
    /**
     * Creates nodes for each path => param entry in $recList via createByPath.
     * Returns path => created node (or null on failure for that path).
     */
    public function loadFromArray(array $recList):array {
        $this->lastError = "";
        $result = [];
        foreach ($recList as $path => $param) {
            $result[$path] = $this->createByPath($path, $param);
        }
        return $result;
    }
    
    // Save node to array //
    /**
     * Walks the tree and returns path => {name, data}. Defaults to the root with a global walk.
     * When $startNode is a non-root node, the walk is limited to that subtree.
     */
    public function saveToArray(?DTree $startNode = null):array {
        $global = true;
        if ($startNode) {
            if (!$startNode->isRoot()) {
                $global = false;
            } 
        } else {    
            $startNode = $this->getRoot();
        }
        $result = [];
        $iterator = new DTreeIterator($startNode, $global);
        foreach ($iterator as $node) {
            $result[$node->getPath()] = $this->getNode($node);
        }
        return $result;
    }

    // Delete child node //
    /**
     * Removes the direct child named $name. Returns false when that child does not exist.
     */
    public function delNode(string $name):bool {
        $this->lastError = "";
        if (isset($this->children[$name])) {
            unset($this->children[$name]);
            return true;
        } 
        $this->lastError = "Child node '$name' not found!";
        $this->throwException($this->lastError, self::ERR_NOT_FOUND);
        return false;
    }

    // Rename node //
    /**
     * Renames child $srcName to $dstName by creating a new child with the same data and removing the old one.
     * Returns false when the source is missing or the destination name already exists. Descendants of the old node are not moved.
     */
    public function renameNode(string $srcName, string $dstName, bool $replace = true):bool {
        $this->lastError = "";
        if (!isset($this->children[$srcName])) {
            $this->lastError = "Child node '$srcName'not found!";
            $this->throwException($this->lastError, self::ERR_NOT_FOUND);
            return false;
        }    
        if (isset($this->children[$dstName])) {
            $this->lastError = "Child node '$dstName' already exists!";
            $this->throwException($this->lastError, self::ERR_DUPLICATE);
            return false;
        }
        // Build a new node 
        $this->buildNode([ 'name' => $dstName, 'data' => $this->children[$srcName]->data, 'parent' => $this, 'replace' => $replace ]);
        unset($this->children[$srcName]);
        if ($this->sort) {
            $this->sortNode();
        }
        return true;
    }

    // Duplicate node (Get new node) //
    /**
     * Copies child $srcName onto $dstNode (or as a detached node when $dstNode is null), optionally cloning object data.
     * Returns the new node, or null when the source is missing or the destination name exists and $replace is false.
     */
    public function dupNode(string $srcName, ?DTree $dstNode = null, ?string $dstName = null, bool $clone = false, bool $replace = true):?DTree {
        $this->lastError = "";
        if (!isset($this->children[$srcName])) {
            $this->lastError = "Child node '$srcName'not found!";
            $this->throwException($this->lastError, self::ERR_NOT_FOUND);
            return null;
        }
        if (!$dstName) $dstName = $srcName;
        if (!$replace && $dstNode && $dstNode->getChild($dstName)) {
            $this->lastError = "Child node '$srcName' in destination node is already exists!";
            $this->throwException($this->lastError, self::ERR_DEST_EXISTS);
            return null;
        }
        if ($clone && is_object($this->children[$srcName]->data)) {
            $srcData = clone $this->children[$srcName]->data;
        } else {
            $srcData = $this->children[$srcName]->data;
        }
        $newNode = $this->buildNode([ 'name' => $dstName, 'data' => $srcData, 'parent' => $dstNode, 'replace' => $replace ]);
        return $newNode;
    }   

    //  Copy Node //
    /**
     * Copies child $srcName onto $dstNode with object data cloned. Default $replace is false.
     */
    public function copyNode(string $srcName, DTree $dstNode, ?string $dstName = null, bool $replace = false):?DTree {
        return $this->dupNode($srcName, $dstNode, $dstName, true, $replace);
    }   

    // Move node //
    /**
     * Moves child $srcName onto $dstNode without cloning data, then deletes the original child.
     * Returns the new node, or null when the duplicate step fails (the original is left in place).
     */
    public function moveNode(string $srcName, DTree $dstNode, bool $replace = false):?DTree {
        $newNode = $this->dupNode($srcName, $dstNode, null, false, $replace);
        if (!$newNode) return null;
        $this->delNode($srcName);
        return $newNode;
    }

    // Serialize node with HMAC //
    /**
     * Serializes this node or the root, then wraps the payload and an HMAC in JSON.
     * When $currentNode is true, the parent link is temporarily cleared so only this subtree is stored. An empty $key stores an empty hash.
     */
    public function serialize(bool $currentNode = false, string $key = 'secret', string $algo = 'sha256'): string {
        // Temporary remove parent //
        if ($currentNode) {
            $parent = $this->parent;
            $this->parent = null;
        }
        // Serialize //
        $data = $currentNode ? serialize($this) : serialize($this->getRoot());
        // Restore parent //
        if ($currentNode) $this->parent = $parent;
        // Hash //
        if ($key === '') {
            $hash = '';
        } else {
            $hash = hash_hmac($algo, $data, $key);
        }
        
        return json_encode(['data' => $data, 'hash' => $hash]);
    }

    // Unserialize node with HMAC verification //
    /**
     * Restores a DTree from JSON produced by serialize. Verifies the HMAC unless both $key and the stored hash are empty.
     * Returns the restored node with parent cleared, or null on invalid data, hash mismatch, or unserialize failure.
     */
    public function unserialize(string $serializedData, array $options = [], string $key = 'secret', string $algo = 'sha256'): ?DTree {
        $this->lastError = "";
        $decoded = json_decode($serializedData, true);
        if (!is_array($decoded) || !isset($decoded['data'], $decoded['hash'])) {
            $this->lastError = "Invalid serialized data!";
            $this->throwException($this->lastError, self::ERR_INVALID_SERIALIZED);
            return null;
        }
        $data = $decoded['data'];
        $hash = $decoded['hash'];
        if ($key !== '' || $hash !== '') {
            $calculatedHash = hash_hmac($algo, $data, $key);
            if (!hash_equals($calculatedHash, $hash)) {
                $this->lastError = "Hash mismatch, data integrity compromised!";
                $this->throwException($this->lastError, self::ERR_HASH);
                return null;
            }    
        }
        $newNode = unserialize($data, $options);
        if ($newNode) {
            $newNode->parent = null;
            return $newNode;
        }
        $this->lastError = "Failed to unserialize data!";
        $this->throwException($this->lastError, self::ERR_UNSERIALIZE);
        return null;
    }

    // Sort children //
    /**
     * Sorts this node's children by key, ascending unless $asc is false. Returns this node.
     */
    public function sortNode(bool $asc = true, int $sortFlag = SORT_REGULAR):?DTree {
        $this->lastError = "";
        if ($asc) {
            ksort($this->children, $sortFlag);
        } else {
            krsort($this->children, $sortFlag);
        }
        return $this;
    }

    // Get root node //
    /**
     * Walks parent links and returns the topmost node.
     */
    public function getRoot():DTree {
        $node = $this;
        while ($node->parent) {
            $node = $node->parent;
        }
        return $node;
    }

    // Get child node //
    /**
     * Returns the direct child named $name, or null when it does not exist.
     */
    public function getChild(string $name):?DTree {
        return $this->children[$name] ?? null;
    }

    // Check whether this is a root node //
    /**
     * Returns true when this node has an empty name and no parent.
     */
    public function isRoot():bool {
        return $this->name === "" && $this->parent === null;
    }

    // Get path from root to current node //
    /**
     * Returns the absolute path from the root to this node, starting with /. The root itself is "/".
     */
    public function getPath():string {
        $node = $this;
        $path = [];
        while ($node->parent) {
            $path[] = $node->name;
            $node = $node->parent;
        }
        return "/" . implode('/', array_reverse($path));
    }

    // Find node by path //
    /**
     * Resolves $path from the root when it starts with /, otherwise from this node. Supports . and .. segments.
     * Returns the node, or null when a segment is missing.
     */
    public function findByPath(string $path):?DTree {
        $path = trim($path);
        if (substr($path, 0, 1) === '/') {
            $currNode = $this->getRoot();
            $path = substr($path, 1);
        } else {
            $currNode = $this;
        }
        $pathList = explode('/', $path);
        foreach ($pathList as $name) {
            if ($name === '' || $name === '.') continue;
            if ($name === '..') {
                if ($currNode->isRoot()) continue;
                $currNode = $currNode->parent;
            } else if (isset($currNode->children[$name])) {
                $currNode = $currNode->children[$name];
            } else {
                return null;
            }
        }
        return $currNode;
    }

    // Seearch node by data //
    /**
     * Finds nodes whose data is identical to $data (===). $global walks from the root; otherwise only this subtree.
     * Returns the first match when $singleResult is true, a list of matches, or null when none are found.
     */
    public function findByData(mixed $data, bool $singleResult = false, bool $global = true):array|DTree|null {
        $nodes = new DTreeIterator($this, $global);
        $result = [];
        foreach($nodes as $node) {
            if ($node->data === $data) {
                if ($singleResult) return $node;
                $result[] = $node;
            }    
        }
        if (count($result) == 0) return null;
        return $result;
    }

    /**
     * Returns this node's name.
     */
    public function __toString():string {
        return $this->name;
    }

}
