<?php
/**
 * UserManager.php - Login, session, and RBAC façade
 *
 * Session (web and CLI), login, password checks, single-session options, and
 * permission checks over User / UserGroup / UserPerm. Application code should
 * use this façade rather than the storage classes directly.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 2.0.0
 * @license MIT
 * @package Paheon\MeowBase2\UserCtrl
 */
namespace Paheon\MeowBase2\UserCtrl;

use InvalidArgumentException;
use Paheon\MeowBase2\HTML\Request;
use Paheon\MeowBase2\MeowBase;
use Paheon\MeowBase2\Router\RouteException;
use Paheon\MeowBase2\SysLog\SysLog;
use Paheon\MeowBase2\Tools\Password;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\Trait\PropertyCtrl;

class UserManager {

    use PropertyCtrl;
    use ErrorCtrl;


    public const ERR_UPDATE_STATUS = 1;
    public const ERR_USER_NOT_FOUND = 2;
    public const ERR_SESSION = 3;
    public const ERR_LOGIN_EXPIRED = 4;
    public const ERR_LOGIN_NOT_FOUND = 5;
    public const ERR_NOT_LOGGED_IN = 6;
    public const ERR_USER_ID = 7;
    public const ERR_OLD_PASSWORD = 8;
    public const ERR_UPDATE_PASSWORD = 9;
    public const ERR_USER_OBJECT = 10;
    public const ERR_USER_GROUP = 11;
    public const ERR_USER_PERM = 12;
    public const ERR_API_KEY = 13;
    public const ERR_JWT = 14;

    // Password types
    const PASSWORD_PLAIN = "plain";
    const PASSWORD_ENCRYPTED = "encrypted";

    // Default login life time
    const LOGIN_LIFE_TIME = 3600;
    
    // Objects //
    protected MeowBase   $meow;
    protected ?User       $userObj = null;
    protected ?UserGroup  $userGroupObj = null;
    protected ?UserPerm   $userPermObj = null;
    protected ?Password   $passwordObj = null;
    protected ?UserApiKey $apiKeys = null;
    protected ?UserJwt $jwt = null;

    // Logined user data //
    protected ?array $user = null;
    protected ?array $userGroup = null;
    protected ?array $userGroupLink = null;
    protected ?array $userPerm = null;
    protected ?array $userPermGroup = null;

    // Configuration //
    protected array  $userConfig = [];
    protected string $configName = "";
    protected bool   $singleLogin = true;
    protected bool   $credentialAuthenticated = false;
    protected bool   $forceLogin = false;
    protected bool   $encrypted = true;    
    protected int    $lifeTime = self::LOGIN_LIFE_TIME;
    protected bool   $enableLog = true;
    protected string $currSessionID = "";
    protected string $sessionVarName = "";

    public function __construct(MeowBase $meow, User $userObj, ?Password $pwdObj = null, ?UserGroup $userGroupObj = null, ?UserPerm $userPermObj = null, array $localConfig = [], string $configName = 'system', ?UserApiKey $apiKey = null, ?UserJwt $jwt = null) {

        $this->denyWrite = array_merge($this->denyWrite, [
            'config', 'userConfig', 'sessionID', 'currSessionID', 'sessionVarName',
            'user', 'userGroup', 'userGroupLink', 'userPerm', 'userPermGroup',
            'userObj', 'userGroupObj', 'userPermObj', 'passwordObj', 'apiKeys', 'jwt', 'meow', 'configName',
            'credentialAuthenticated',
        ]);
        $this->varMap['sessionID'] = 'currSessionID';

        // Set MeowBase object //
        $this->meow = $meow;

        // Set User Object //
        $this->userObj = $userObj;

        // Set Password Object //
        if ($pwdObj) {
            $this->passwordObj = $pwdObj;
        } else {
            $this->passwordObj = null;
        }

        // Set config object //
        $this->configName = $configName;
        $ctrlAll = $this->meow->config->data['UserCtrl'] ?? [];
        $this->userConfig = is_array($ctrlAll[$configName] ?? null) ? $ctrlAll[$configName] : [];
        $this->userConfig = array_merge($this->userConfig, $localConfig);

        
        // Set User Group Object //
        if ($userGroupObj) {
            $this->userGroupObj = $userGroupObj;
        }

        // Set User Perm Object //
        if ($userPermObj) {
            $this->userPermObj = $userPermObj;
        }

        $this->apiKeys = $apiKey;
        $this->jwt = $jwt;

        // Set session//
        $this->sessionVarName = $this->userConfig['sessionVarName'] ?? "meow_user";
        $this->ensureSession();

        // Set configuration //
        $passwordType = $this->userConfig['passwordType']
            ?? ($this->userConfig['password']['type'] ?? self::PASSWORD_ENCRYPTED);
        $this->encrypted = $passwordType !== self::PASSWORD_PLAIN;
        $this->enableLog = $this->userConfig['enableLog'] ?? true;
        $this->singleLogin = $this->userConfig['singleLogin'] ?? true;
        $this->forceLogin = $this->userConfig['forceLogin'] ?? false;
        $this->lifeTime = $this->userConfig['lifeTime'] ?? self::LOGIN_LIFE_TIME;
    }

    public static function resetSharedLocalSessions(): void {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        foreach (array_keys($_SESSION) as $key) {
            if (is_string($key) && (str_starts_with($key, 'meow_user') || str_starts_with($key, 'userctrl_'))) {
                unset($_SESSION[$key]);
            }
        }
    }

    protected function ensureSession(): void {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            if (PHP_SAPI === 'cli' && session_id() === '') {
                $cliId = $this->userConfig['cliSessionID']
                    ?? ($this->meow->config->data['MeowBase']['cliSessionID'] ?? 'meow20260903001');
                session_id((string)$cliId);
            }
            if (session_status() !== PHP_SESSION_ACTIVE) {
                session_start();
            }
        }
        $this->currSessionID = session_id() ?: $this->currSessionID;
    }

    protected function clearSessionVar(): void {
        $this->ensureSession();
        unset($_SESSION[$this->sessionVarName]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function &getSessionVar(): array {
        $this->ensureSession();
        if (!isset($_SESSION[$this->sessionVarName]) || !is_array($_SESSION[$this->sessionVarName])) {
            $_SESSION[$this->sessionVarName] = [];
        }
        return $_SESSION[$this->sessionVarName];
    }

    // Login user //
    public function login(string $loginName, string $password, ?bool $forceLogin = null): bool {
        $this->lastError = "";

        // Log login attempt (never log the password) //
        if ($this->enableLog) {
            $this->meow->log->sysLog(__METHOD__ . " - Login attempt: loginName=" . $loginName, SysLog::INFO);
        }
        
        // Set force login //
        $force = $forceLogin ?? ($this->forceLogin ?? false);
        $currTime = time();

        // Check if already logged in
        if (!$force && $this->isLoggedIn()) {
            // Update user status and session //
            if ($this->updateUserStatus(true, $currTime)) {
                $this->touchSession($currTime);    
            } else {
                $this->lastError = "Failed to update user status";
                if ($this->enableLog) {
                    $this->meow->log->sysLog(__METHOD__ . " - Login failed: loginName=" . $loginName . ", " . $this->lastError, SysLog::WARNING);
                }
                $this->throwException($this->lastError, self::ERR_UPDATE_STATUS);
                return false;
            }
            return true;
        }

        // Get user data //
        $userRec = $this->getUserByLoginName($loginName, false);
        if (!$userRec) {
            $this->lastError = "User not found";
            if ($this->enableLog) {
                $this->meow->log->sysLog(__METHOD__ . " - Login failed: loginName=" . $loginName . ", " . $this->lastError, SysLog::WARNING);
            }
            $this->throwException($this->lastError, self::ERR_USER_NOT_FOUND);
            return false;
        }

        // Check password 
        if (!$this->checkPassword($password, $userRec['password'])) {
            $this->lastError = "Invalid password";
            if ($this->enableLog) $this->meow->log->sysLog(__METHOD__ . " - Login failed: loginName=".$loginName.", ". $this->lastError, SysLog::WARNING);
            $this->throwException($this->lastError, self::ERR_SESSION);
            return false;
        }

        // Update user status and session //
        $userID = $userRec['userID'];
        if ($this->updateUserStatus(true, $currTime, $this->currSessionID, $currTime, $userID)) {
            $session = &$this->getSessionVar();
            $session['userID'] = $userID;
            $session['loginName'] = $loginName;
            $session['login'] = true;
            $session['loginStartTime'] = $currTime;
            $this->loadCurrentUserData($userID);
        } else {
            $this->user = null;
            $this->lastError = "Failed to update user status";
            if ($this->enableLog) $this->meow->log->sysLog(__METHOD__ . " - Login failed: ". $this->lastError);
            $this->throwException($this->lastError, self::ERR_UPDATE_STATUS);
            return false;
        }
        if ($this->enableLog) $this->meow->log->sysLog(__METHOD__ . " - Login successful: loginName=".$loginName.", userID=".$userID, SysLog::INFO);
        return true;
    }

    // Logout user
    public function logout(): void {
        $this->lastError = "";

        // Log last active time //

        if ($this->enableLog) $this->meow->log->sysLog(__METHOD__ . " - Logout attempt", SysLog::INFO);
        $error = true;
        if ($this->updateUserStatus(false, time())) {
            $error = false;
        }

        // Remove session and user data //
        $this->clearSessionVar();
        
        // Clear all user records in UserManager
        $this->user = null;
        $this->userGroup = null;
        $this->userGroupLink = null;
        $this->userPerm = null;
        $this->userPermGroup = null;

        if ($error) {
            $this->lastError = "Failed to update user status";
            if ($this->enableLog) $this->meow->log->sysLog(__METHOD__ . " - Logout failed: ". $this->lastError, SysLog::WARNING);
            $this->throwException($this->lastError, self::ERR_UPDATE_STATUS);
        }
    }

    // Continue Last Login
    public function continueLogin(): bool {
        $this->lastError = "";

        // Session exists? //
        $session = &$this->getSessionVar();
        $loginLifeTime = $session['loginLifeTime'] ?? null;
        if ($loginLifeTime && $loginLifeTime < time() ) {
            $this->lastError = "Login life time expired";
            $this->throwException($this->lastError, self::ERR_LOGIN_EXPIRED);
            return false;
        }

        // Get login name from session
        $loginName = $session['loginName'] ?? null;
        $userID = array_key_exists('userID', $session) ? (int)$session['userID'] : null;
        if ($loginName === null || $loginName === '' || $userID === null) {
            $this->lastError = "Login name or user ID not found";
            $this->throwException($this->lastError, self::ERR_LOGIN_NOT_FOUND);
            return false;
        }
        // Get user data //
        if ($loginName) {
            $userRec = $this->getUserByLoginName($loginName, true);
        } else {
            $userRec = $this->getUserByID($userID, true, false);
        }
        if (!$userRec) {
            $this->lastError = "User not found";
            $this->throwException($this->lastError, self::ERR_USER_NOT_FOUND);
            return false;
        }
        
        // Store user record in UserManager
        $this->user = $userRec;
        
        // Load user groups and permissions into cache for efficiency
        $this->loadCurrentUserData($userID);
        
        return true;
    }

    // Check if user is logged in
    public function isLoggedIn(bool $forceLogout = true): bool {
        $this->lastError = "";

        // Session exists? //
        $session = &$this->getSessionVar();
        if (!$session || !$this->user) {
            $this->lastError = "Session not found";
            $this->throwException($this->lastError, self::ERR_SESSION);
            return false;
        }
        // Time out //
        $loginLifeTime = $session['loginLifeTime'] ?? null;
        if ($loginLifeTime && $loginLifeTime < time() ) {
            if ($forceLogout) {
                $this->logout();    // force logout
            }
            $this->lastError = "Login life time expired";
            $this->throwException($this->lastError, self::ERR_SESSION);
            return false;
        }

        // Single login //
        $userRec = $this->user;
        if ($this->singleLogin && (!isset($userRec['sessionID']) || $userRec['sessionID'] !== $this->currSessionID)) {
            $this->lastError = "Session ID mismatch, sessionID in session=".$this->currSessionID.", sessionID in DB=".($userRec['sessionID'] ?? 'null');
            if ($forceLogout) {
                $this->lastError .= ", force logout";
                if ($this->enableLog) $this->meow->log->sysLog(__METHOD__ . " - Session ID mismatch, sessionID in session=".$this->currSessionID.", sessionID in DB=".($userRec['sessionID'] ?? 'null').", force logout", SysLog::WARNING);
                $this->logout();
            } 
            $this->throwException($this->lastError, self::ERR_SESSION);
            return false;
        }

        return true;
    }

    public function resolveUserID(?int $userID = null): ?int {
        $this->lastError = "";

        if ($userID !== null) {
            return $userID;
        }
        if ($this->credentialAuthenticated && is_array($this->user) && array_key_exists('userID', $this->user)) {
            return (int) $this->user['userID'];
        }
        if (!$this->isLoggedIn()) {
            $this->lastError = "User not logged in";
            $this->throwException($this->lastError, self::ERR_NOT_LOGGED_IN);
            return null;
        }

        $userRec = $this->user ?? null;
        if (!$userRec || !isset($userRec['userID'])) {
            $this->lastError = "User ID not found";
            $this->throwException($this->lastError, self::ERR_USER_ID);
            return null;
        }

        return (int)$userRec['userID'];
    }

    // Touch login time
    public function touchSession(?int $currTime = null): bool {
        $session = &$this->getSessionVar();
        $currTime = $currTime ?? time();
        $session['loginLastActive'] = $currTime;
        $session['loginLifeTime'] = $currTime + $this->lifeTime;
        return true;
    }

    // Get session ID from DB //
    public function getSessionID(): ?string {
        $this->lastError = "";

        // Check if user is logged in //
        if (!$this->isLoggedIn()) {
            $this->lastError = "User not logged in";
            $this->throwException($this->lastError, self::ERR_NOT_LOGGED_IN);
            return null;
        }

        $userRec = $this->user ?? null;
        return $userRec['sessionID'] ?? null;
    }
       
    // Change password //
    public function changePassword(?string $newPassword = null, ?string $oldPassword = null):string|false {
        $this->lastError = "";

        // Verify old password //
        if ($oldPassword !== null) {

            if (!$this->isLoggedIn()) {
                $this->lastError = "User not logged in";
                $this->throwException($this->lastError, self::ERR_NOT_LOGGED_IN);
                return false;
            } 

            $userRec = $this->user ?? null;
            if (!$userRec || !$this->checkPassword($oldPassword, (string)($userRec['password'] ?? ''))) {
                $this->lastError = "Invalid old password";
                $this->throwException($this->lastError, self::ERR_OLD_PASSWORD);
                return false;
            }    
        }

        // Generate new password //
        if ($newPassword === null) {
            $newPassword = $this->genPassword();
        }
        $newPasswordHash = $this->getPasswordHash($newPassword);

        // Update password //
        $currTime = time();
        if (!$this->updatePassword($newPasswordHash)) {
            $this->lastError = "Failed to update password";
            $this->throwException($this->lastError, self::ERR_UPDATE_PASSWORD);
            return false;
        }
        return $newPassword;
    }

    //---------- Helper Methods ----------//

    // Check password //
    public function checkPassword(string $password, string $hash): bool {
        if (!$this->passwordObj || !$this->encrypted) {
            // Plain text comparison //
            return $password === $hash;
        }
        return $this->passwordObj->checkPassword($password, $hash);
    }

    // Get password hash //
    public function getPasswordHash(string $password): string {
        if (!$this->passwordObj || !$this->encrypted) {
            return $password;
        }
        return $this->passwordObj->getPasswordHash($password);
    }

    // Generate password //
    public function genPassword(): string {
        if (!$this->passwordObj) {
            // Generate simple random password //
            return bin2hex(random_bytes(8));
        }
        return $this->passwordObj->genPassword();
    }

    // Get user by ID //
    public function getUserByID(int $userID, bool $forceLoad = false, bool $checkExists = false): ?array {
        return $this->userObj->getUserByID($userID, $forceLoad, $checkExists);
    }

    // Get user by login name //
    public function getUserByLoginName(string $loginName, bool $forceLoad = false): ?array {
        return $this->userObj->getUserByLoginName($loginName, $forceLoad);
    }

    // Update user status //
    public function updateUserStatus(bool $login, int $lastActiveTime, ?string $sessionID = null, ?int $loginTime = null, ?int $userID = null): bool {
        $this->lastError = "";
        $resolvedUserID = $userID ?? $this->resolveUserID();
        if ($resolvedUserID === null) {
            $this->lastError = "User ID not found";
            $this->throwException($this->lastError, self::ERR_USER_ID);
            return false;
        }
        $result = $this->userObj->updateUserStatus($login, $lastActiveTime, $sessionID ?? $this->currSessionID, $loginTime, $resolvedUserID);
        if ($result) {
            // Update user record in UserManager
            $updateRec = $this->userObj->getUserByID($resolvedUserID, true); 
            if ($updateRec) {
                $this->user = $updateRec;
                $this->touchSession($loginTime);
            }
        }
        return $result;
    }

    // Update password //
    public function updatePassword(string $passwordHash, ?int $userID = null): bool {
        $this->lastError = "";
        $resolvedUserID = $userID ?? $this->resolveUserID();
        if ($resolvedUserID === null) {
            $this->lastError = "User ID not found";
            $this->throwException($this->lastError, self::ERR_USER_ID);
            return false;
        }
        return $this->userObj->updatePassword($passwordHash, $resolvedUserID);
    }

    //---------- User CRUD Methods ----------//

    // Create user //
    public function createUser(string $loginName, string $password, array $fieldList = []): int {
        $this->lastError = "";
        $passwordHash = $this->getPasswordHash($password);
        $result = $this->userObj->createUser($loginName, $passwordHash, $fieldList);
        if ($result < 0) {
            $this->lastError = $this->userObj->lastError;
            $this->throwException($this->lastError, self::ERR_USER_OBJECT);
            return -10;
        }
        return $result;
    }

    // Update user //
    public function updateUser(array $fieldList, ?int $userID = null): bool {
        $this->lastError = "";
        if (isset($fieldList['password'])) {
            $fieldList['password'] = $this->getPasswordHash($fieldList['password']);
        }
        $currUserID = $this->resolveUserID();
        $resolvedUserID = $userID ?? $currUserID;
        if ($resolvedUserID === null) {
            $this->lastError = "User ID not found";
            $this->throwException($this->lastError, self::ERR_USER_ID);
            return false;
        }
        $result = $this->userObj->updateUser($fieldList, $resolvedUserID);
        if ($resolvedUserID === $currUserID && $result) {
            // Load user groups and permissions into cache for efficiency
            $this->loadCurrentUserData($currUserID);
        }
        return $result;
    }

    // Delete user //
    public function delUser(?int $userID = null): bool {
        $this->lastError = "";
        $currUserID = $this->resolveUserID();
        $resolvedUserID = $userID ?? $currUserID;
        if ($resolvedUserID === null) {
            $this->lastError = "User ID not found";
            $this->throwException($this->lastError, self::ERR_USER_ID);
            return false;
        }
        // Force logout if current user is being deleted
        if ($resolvedUserID === $currUserID) {
            $this->logout();
        }

        return $this->userObj->delUser($resolvedUserID);
    }

    //---------- Group CRUD Methods ----------//

    // Create user group //
    public function createUserGroup(string $userGroupName, array $fieldList = []): int {
        $this->lastError = "";
        if (!$this->userGroupObj) {
            $this->lastError = "UserGroup object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_GROUP);
            return -11;
        }
        return $this->userGroupObj->createUserGroup($userGroupName, $fieldList);
    }

    // Get user group by ID //
    public function getUserGroupByID(int $userGroupID, bool $forceLoad = false, bool $checkExists = false): ?array {
        $this->lastError = "";
        if (!$this->userGroupObj) {
            $this->lastError = "UserGroup object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_GROUP);
            return null;
        }
        if (isset($this->userGroup[$userGroupID])) {
            return $this->userGroup[$userGroupID];
        }
        $groupRec = $this->userGroupObj->getUserGroupByID($userGroupID, $forceLoad, $checkExists);
        if (in_array($userGroupID, $this->userGroupLink)) {
            $this->userGroup[$userGroupID] = $groupRec;
        }
        return $groupRec;
    }

    // Get user group by name //
    public function getUserGroupByName(string $userGroupName, bool $forceLoad = false): ?array {
        $this->lastError = "";
        if (!$this->userGroupObj) {
            $this->lastError = "UserGroup object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_GROUP);
            return null;
        }
        return $this->userGroupObj->getUserGroupByName($userGroupName, $forceLoad);
    }

    // Update user group //
    public function updateUserGroup(array $fieldList, ?int $userGroupID = null): bool {
        $this->lastError = "";
        if (!$this->userGroupObj) {
            $this->lastError = "UserGroup object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_GROUP);
            return false;
        }
        if (isset($this->userGroup[$userGroupID])) {
            unset($this->userGroup[$userGroupID]);
        }
        return $this->userGroupObj->updateUserGroup($fieldList, $userGroupID);
    }

    // Delete user group //
    public function delUserGroup(?int $userGroupID = null): bool {
        $this->lastError = "";
        if (!$this->userGroupObj) {
            $this->lastError = "UserGroup object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_GROUP);
            return false;
        }
        if (isset($this->userGroup[$userGroupID])) {
            unset($this->userGroup[$userGroupID]);
        }
        return $this->userGroupObj->delUserGroup($userGroupID);
    }

    // Add user to group //
    public function addUserToGroup(int $userID, int $userGroupID): bool {
        $this->lastError = "";
        if (!$this->userGroupObj) {
            $this->lastError = "UserGroup object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_GROUP);
            return false;
        }
        // Delete cache to force reload //
        $result = $this->userGroupObj->addUserToGroup($userID, $userGroupID);
        if ($result) {
            // Load user groups link again //
            $groups = $this->getGroupsByUser($userID, true);
            if (is_array($groups)) {
                // Store group links (array of group records)
                $this->userGroupLink = $groups;
            }        
        }    
        return $result;
    }

    // Remove user from group //
    public function delUserFromGroup(int $userID, ?int $userGroupID = null): bool {
        $this->lastError = "";
        if (!$this->userGroupObj) {
            $this->lastError = "UserGroup object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_GROUP);
            return false;
        }
        
        return $this->userGroupObj->delUserFromGroup($userID, $userGroupID);
    }

    // Get users in group //
    public function getUsersInGroup(?int $userGroupID = null, bool $forceLoad = false): ?array {
        $this->lastError = "";
        if (!$this->userGroupObj) {
            $this->lastError = "UserGroup object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_GROUP);
            return null;
        }
        return $this->userGroupObj->getUsersInGroup($userGroupID, $forceLoad);
    }

    // Get groups by user //
    public function getGroupsByUser(int $userID, bool $forceLoad = false): ?array {
        $this->lastError = "";
        if (!$this->userGroupObj) {
            $this->lastError = "UserGroup object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_GROUP);
            return null;
        }
        if (is_array($this->userGroupLink) && !$forceLoad) {
            return $this->userGroupLink;
        }    
        $groupLinkRec = $this->userGroupObj->getGroupsByUser($userID, $forceLoad);
        $currUserID = $this->resolveUserID();
        if ($currUserID === $userID) {
            $this->userGroupLink = $groupLinkRec;
        }    
        return $groupLinkRec;
    }

    //---------- Permission CRUD Methods ----------//

    // Get user permission //
    public function getUserPermission(int $userID, string $item): ?array {
        $this->lastError = "";
        if (!$this->userPermObj) {
            $this->lastError = "UserPerm object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_PERM);
            return null;
        }
        if (isset($this->userPerm[$item])) {
            return $this->userPerm[$item];
        } 
        $userPerms = $this->userPermObj->getUserPerm($userID, $item);
        if (is_array($userPerms)) {
            $this->userPerm[$item] = $userPerms;
        }
        return $userPerms;
    }

    // Set user permission //
    public function setUserPermission(int $userID, string $item, string $permission, int $value): bool {
        $this->lastError = "";
        if (!$this->userPermObj) {
            $this->lastError = "UserPerm object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_PERM);
            return false;
        }
        // Clear cache to force reload //
        unset($this->userPerm[$item]);

        return $this->userPermObj->setUserPerm($userID, $item, $permission, $value);
    }

    // Delete user permission //
    public function delUserPermission(int $userID, string $item, ?string $permission = null): bool {
        $this->lastError = "";
        if (!$this->userPermObj) {
            $this->lastError = "UserPerm object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_PERM);
            return false;
        }
        // Clear cache to force reload //
        if (isset($this->userPerm[$item])) {
            unset($this->userPerm[$item]);
        }
        return $this->userPermObj->delUserPerm($userID, $item, $permission);
    }

    // Get group permission //
    public function getGroupPermission(int $userGroupID, string $item, ?int $userID = null): ?array {
        $this->lastError = "";
        if (!$this->userPermObj) {
            $this->lastError = "UserPerm object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_PERM);
            return null;
        }
        if (isset($this->userPermGroup[$userGroupID][$item])) {
            return $this->userPermGroup[$userGroupID][$item];
        }
        $groupLinkRec = $this->userPermObj->getGroupPerm($userGroupID, $item);
        $currUserID = $this->resolveUserID();
        $userID = $userID ?? $currUserID;
        if ($userID !== null && $currUserID === $userID) {
            $this->userPermGroup[$userGroupID][$item] = $groupLinkRec;
        }    
        return $groupLinkRec;
    }

    // Set group permission //
    public function setGroupPermission(int $userGroupID, string $item, string $permission, int $value): bool {
        $this->lastError = "";
        if (!$this->userPermObj) {
            $this->lastError = "UserPerm object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_PERM);
            return false;
        }
        // Clear cache to force reload //
        if (isset($this->userPermGroup[$userGroupID][$item])) {
            unset($this->userPermGroup[$userGroupID][$item]);
        }
        return $this->userPermObj->setGroupPerm($userGroupID, $item, $permission, $value);
    }

    // Delete group permission //
    public function delGroupPermission(int $userGroupID, string $item, ?string $permission = null): bool {
        $this->lastError = "";
        if (!$this->userPermObj) {
            $this->lastError = "UserPerm object not initialized";
            $this->throwException($this->lastError, self::ERR_USER_PERM);
            return false;
        }
        // Clear cache to force reload //
        if (isset($this->userPermGroup[$userGroupID][$item])) {
            unset($this->userPermGroup[$userGroupID][$item]);
        }
        return $this->userPermObj->delGroupPerm($userGroupID, $item, $permission);
    }

    //---------- Permission Check Methods (整合 userPerm 和 userGroup) ----------//

    // Check user permission (including group permissions) //
    public function checkUserPermission(string $item, string $permission, string|int $level = 0, ?int $userID = null): bool {
        $this->lastError = "";
        
        // Resolve user ID //
        $currentUserID = $this->resolveUserID();
        $resolvedUserID = $userID ?? $currentUserID;
        if ($resolvedUserID === null) {
            $this->lastError = "User ID not found";
            $this->throwException($this->lastError, self::ERR_USER_ID);
            return false;
        }

        // Check if this is current logged-in user to use cache
        $isCurrentUser = ($currentUserID !== null && $resolvedUserID === $currentUserID);

        // Check user-specific permission first //
        if ($this->userPermObj) {
            $userPerms = null;
            
            // Use cache if available for current user
            if ($isCurrentUser && isset($this->userPerm[$item]) && isset($this->userPerm[$item][$permission])) {
                $permValue = $this->userPerm[$item][$permission];
                if ($permValue > $level) {
                    return true;
                }
            } else {
                // Load from storage
                $userPerms = $this->getUserPermission($resolvedUserID, $item);
                if (isset($userPerms[$permission])) {
                    // Cache if current user
                    if ($isCurrentUser) {
                        $this->userPerm[$item][$permission] = (int)$userPerms[$permission];
                    }
                    $permValue = (int)$userPerms[$permission];
                    if ($permValue > $level) {
                        return true;
                    }
                }
            }
        }

        // Check group permissions if userGroup is available //
        if ($this->userGroupObj && $this->userPermObj) {
            if (is_array($this->userGroupLink)) {
                $groupIDList = $this->userGroupLink;
            } else {
                $groupIDList = $this->getGroupsByUser($resolvedUserID, false);
                if ($isCurrentUser) {
                    $this->userGroupLink = $groupIDList;
                }
            }
            if (is_array($groupIDList)) {
                foreach ($groupIDList as $groupID) {
                    // Get permission value from cache if available
                    if (isset($this->userPermGroup[$groupID][$item][$permission])) {
                        $permValue = (int)$this->userPermGroup[$groupID][$item][$permission];
                    } else {   
                        $this->userPermGroup[$groupID][$item] = $permValue = $this->getGroupPermission($groupID, $item);
                        if (isset($permValue[$permission])) {
                            $permValue = (int)$permValue[$permission];
                        } else {
                            continue;
                        }
                    }        
                    if ($permValue > $level) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    // Get user permission value (including group permissions) //
    public function getUserPermissionValue(string $item, string $permission, ?int $userID = null): array {
        $this->lastError = "";
        $permValueList = [];
        
        // Resolve user ID //
        $currentUserID = $this->resolveUserID();
        $resolvedUserID = $userID ?? $currentUserID;
        if ($resolvedUserID === null) {
            $this->lastError = "User ID not found";
            $this->throwException($this->lastError, self::ERR_USER_ID);
            return $permValueList;
        }

        // Check if this is current logged-in user to use cache
        $isCurrentUser = ($currentUserID !== null && $resolvedUserID === $currentUserID);

        // Check user-specific permission first //
        $userPermValue = [];
        if ($this->userPermObj) {

            // Use cache if available for current user
            if ($isCurrentUser && isset($this->userPerm[$item][$permission])) {
                $permValueList[0] = $this->userPerm[$item][$permission];
            } else {
                // Load from storage
                $userPerms = $this->getUserPermission($resolvedUserID, $item);
                if (isset($userPerms[$permission])) {
                    // Cache if current user
                    if ($isCurrentUser) {
                        $this->userPerm[$item][$permission] = (int)$userPerms[$permission];
                    }
                    $permValueList[0] = (int)$userPerms[$permission];
                }
            }
        }

        // Check group permissions if userGroup is available //
        if ($this->userGroupObj && $this->userPermObj) {
            if (is_array($this->userGroupLink)) {
                $groupIDList = $this->userGroupLink;
            } else {
                $groupIDList = $this->getGroupsByUser($resolvedUserID, false);
                if ($isCurrentUser) {
                    $this->userGroupLink = $groupIDList;
                }
            }
            if (is_array($groupIDList)) {
                foreach ($groupIDList as $groupID) {
                    if (isset($this->userPermGroup[$groupID][$item][$permission])) {
                        $permValue = (int)$this->userPermGroup[$groupID][$item][$permission];
                    } else {
                        $this->userPermGroup[$groupID][$item] = $permValue = $this->getGroupPermission($groupID, $item);
                        if (isset($permValue[$permission])) {
                            $permValue = (int)$permValue[$permission];
                        } else {
                            continue;
                        }
                    }        
                    $permValueList[$groupID] = $permValue;
                }
            }
        }

        return $permValueList;
    }

    //---------- Internal Helper Methods ----------//

    // Load current user's groups and permissions into cache for efficiency
    protected function loadCurrentUserData(int $userID): void {
        // Load user groups if UserGroup is available
        $this->userGroupLink = null;
        $this->userGroup = [];
        if ($this->userGroupObj) {
            // Get groups for current user
            $groups = $this->getGroupsByUser($userID, false);
            if (is_array($groups)) {
                // Store group links (array of group records)
                $this->userGroupLink = $groups;
            }
        }
        
        // Initialize permission caches
        $this->userPerm = [];
        $this->userPermGroup = [];
        
        // Note: Permissions are loaded on-demand when needed
        // They will be cached in $this->userPerm and $this->userPermGroup
    }

    public function issueApiKey(int $userID, string $name = ''): string {
        $keys = $this->requireApiKeys();
        $options = $this->apiKeyOptions();
        return $keys->issue($userID, $name, $options['ttl'], $options['prefixLength']);
    }

    public function revokeApiKey(string $token): bool {
        return $this->requireApiKeys()->revoke($token);
    }

    protected function requireApiKeys(): UserApiKey {
        if ($this->apiKeys === null) {
            throw new InvalidArgumentException('API key store is not configured', self::ERR_API_KEY);
        }
        return $this->apiKeys;
    }

    public function issueJwt(int $userID): string {
        return $this->requireJwt()->issue($userID);
    }

    public function revokeJwt(string $token): bool {
        return $this->requireJwt()->revoke($token);
    }

    protected function requireJwt(): UserJwt {
        if ($this->jwt === null) {
            throw new InvalidArgumentException('JWT is not configured', self::ERR_JWT);
        }
        return $this->jwt;
    }

    /**
     * @return array{ttl: int, prefixLength: int}
     */
    protected function apiKeyOptions(): array {
        $auth = $this->userConfig['auth'] ?? null;
        $apiKey = is_array($auth) ? ($auth['apiKey'] ?? null) : null;
        if (!is_array($apiKey)) {
            $apiKey = [];
        }
        return [
            'ttl' => (int) ($apiKey['ttl'] ?? 0),
            'prefixLength' => (int) ($apiKey['prefixLength'] ?? 8),
        ];
    }

    /**
     * Resolve session, API key, or JWT into the current user.
     * Returns ROUTE_EXP_SKIP or ROUTE_EXP_UNAUTHORIZED. Does not touch login status.
     */
    public function authenticate(Request $request, ?array $methods = null, ?bool $require = null): int {
        $this->credentialAuthenticated = false;
        $configured = $this->userConfig['auth']['methods'] ?? ['session'];
        if (!is_array($configured)) {
            $configured = ['session'];
        }
        $allowed = $methods === null ? $configured : array_values(array_intersect($configured, $methods));
        $require = $require ?? (bool) ($this->userConfig['auth']['require'] ?? false);
        $public = $this->userConfig['auth']['publicPaths'] ?? [];
        $path = $request->getPath();
        if ($this->isPublicPath($path, is_array($public) ? $public : [])) {
            return RouteException::ROUTE_EXP_SKIP;
        }
        $presented = $this->presentedMethod($request);
        if ($presented !== null && !in_array($presented, $allowed, true)) {
            return RouteException::ROUTE_EXP_UNAUTHORIZED;
        }
        $userID = $this->userIdFromCredential($request, $presented);
        if ($userID === null) {
            if ($presented !== null || $require) {
                return RouteException::ROUTE_EXP_UNAUTHORIZED;
            }
            return RouteException::ROUTE_EXP_SKIP;
        }
        $userRec = $this->getUserByID($userID, true, false);
        if (!$userRec) {
            return RouteException::ROUTE_EXP_UNAUTHORIZED;
        }
        $this->user = $userRec;
        if ($presented === 'apiKey' || $presented === 'jwt') {
            $this->credentialAuthenticated = true;
        }
        $this->loadCurrentUserData($userID);
        return RouteException::ROUTE_EXP_SKIP;
    }

    private function presentedMethod(Request $request): ?string {
        $authorization = $this->credentialHeader($request, 'Authorization', 'HTTP_AUTHORIZATION');
        if ($authorization !== '' && strncasecmp($authorization, 'Bearer ', 7) === 0) {
            return 'jwt';
        }
        $apiKey = $this->credentialHeader($request, 'X-Api-Key', 'HTTP_X_API_KEY');
        if ($apiKey !== '') {
            return 'apiKey';
        }
        $session = $this->getSessionVar();
        if (($session['login'] ?? null) === true && array_key_exists('userID', $session)) {
            return 'session';
        }
        return null;
    }

    private function userIdFromCredential(Request $request, ?string $presented): ?int {
        if ($presented === 'jwt') {
            if ($this->jwt === null) {
                return null;
            }
            $token = trim(substr($this->credentialHeader($request, 'Authorization', 'HTTP_AUTHORIZATION'), 7));
            if ($token === '') {
                return null;
            }
            return $this->jwt->verify($token);
        }
        if ($presented === 'apiKey') {
            if ($this->apiKeys === null) {
                return null;
            }
            return $this->apiKeys->verify($this->credentialHeader($request, 'X-Api-Key', 'HTTP_X_API_KEY'));
        }
        if ($presented === 'session') {
            $session = $this->getSessionVar();
            if (!array_key_exists('userID', $session) || $session['userID'] === null || $session['userID'] === '') {
                return null;
            }
            $loginLifeTime = $session['loginLifeTime'] ?? null;
            if ($loginLifeTime && $loginLifeTime < time()) {
                return null;
            }
            $userID = (int) $session['userID'];
            if (!$this->singleLogin) {
                return $userID;
            }
            $userRec = $this->getUserByID($userID, true, false);
            if (!is_array($userRec) || !isset($userRec['sessionID']) || $userRec['sessionID'] !== $this->currSessionID) {
                return null;
            }
            return $userID;
        }
        return null;
    }

    /**
     * @param list<mixed> $public
     */
    private function isPublicPath(string $path, array $public): bool {
        $path = $this->normalizeRequestPath($path);
        foreach ($public as $entry) {
            $entry = (string) $entry;
            if ($path === $entry) {
                return true;
            }
            // Keep a trailing slash so the entry stays a prefix.
            if (str_ends_with($entry, '/') && str_starts_with($path, $entry)) {
                return true;
            }
        }
        return false;
    }

    private function normalizeRequestPath(string $path): string {
        if ($path === '') {
            return '/';
        }
        while (str_contains($path, '//')) {
            $path = str_replace('//', '/', $path);
        }
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        return $path === '' ? '/' : $path;
    }

    private function credentialHeader(Request $request, string $infoKey, string $serverKey): string {
        $info = $request->info;
        if (is_array($info) && array_key_exists($infoKey, $info) && is_scalar($info[$infoKey])) {
            $value = trim((string) $info[$infoKey]);
            if ($value !== '') {
                return $value;
            }
        }
        $server = $_SERVER[$serverKey] ?? '';
        return is_scalar($server) ? trim((string) $server) : '';
    }

}
