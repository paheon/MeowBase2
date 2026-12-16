<?php
/**
 * MailBox.php - IMAP client over Webklex PHPIMAP
 *
 * Connects to one or more IMAP accounts, switches folders, and fetches/parses
 * messages. Settings come from MailBoxFactory / Config Mail.MailBox. Use when the
 * application must read inbound mail rather than only send.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Mail
 */
namespace Paheon\MeowBase2\Mail;

use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\SysLog\SysLog;
use Psr\Log\LogLevel;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Support\FolderCollection;

class MailBox {

    use PropertyCtrl;
    use ErrorCtrl;


    public const ERR_EMPTY_ACCOUNT = 1;
    public const ERR_CONNECT = 2;
    public const ERR_DISCONNECT = 3;
    public const ERR_ACCOUNT_CONFIG = 4;
    public const ERR_CLIENT = 5;
    public const ERR_FOLDER = 6;
    public const ERR_FOLDERS = 7;

    protected ?ClientManager $manager = null;
    protected ?Client $client = null;
    protected ?SysLog $log = null;
    protected string $account = 'default';
    protected string $logPath = '';
    protected string $logPrefix = 'mailbox_';
    protected bool $autoConnect = false;
    /** @var array<string, mixed> */
    protected array $clientConfig = [];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = []) {
        $this->denyWrite = array_merge($this->denyWrite, [
            'manager',
            'client',
            'log',
            'clientConfig',
        ]);
        $this->denyRead = array_merge($this->denyRead, ['config']);

        if (isset($config['exceptions'])) {
            $this->useException = (bool)$config['exceptions'];
        }

        $this->setConfig($config);

        if ($this->autoConnect) {
            $this->connect();
        }
    }

    /**
     * @param array<string, mixed> $setting
     */
    public function setConfig(array $setting = []): void {
        if (isset($setting['account'])) {
            $this->account = (string)$setting['account'];
        }
        if (isset($setting['autoConnect'])) {
            $this->autoConnect = (bool)$setting['autoConnect'];
        }
        if (isset($setting['logPath'])) {
            $this->logPath = (string)$setting['logPath'];
        }
        if (isset($setting['logPrefix'])) {
            $this->logPrefix = (string)$setting['logPrefix'];
        }
        if (isset($setting['exceptions'])) {
            $this->useException = (bool)$setting['exceptions'];
        }

        if (isset($setting['client']) && is_array($setting['client'])) {
            $this->clientConfig = $setting['client'];
        } elseif ($setting !== []) {
            $this->clientConfig = MailBoxFactory::buildWebklexConfig($setting);
        }

        $this->manager = new ClientManager($this->clientConfig);
        $this->client = null;

        if (!empty($this->logPath)) {
            $options = [];
            if ($this->logPrefix !== '') {
                $options['prefix'] = $this->logPrefix;
            }
            $this->log = new SysLog($this->logPath, LogLevel::DEBUG, $options);
        }
    }

    public function setAccount(string $account): bool {
        $this->lastError = '';
        $account = trim($account);
        if ($account === '') {
            $this->lastError = 'Account name cannot be empty';
            $this->throwException($this->lastError, self::ERR_EMPTY_ACCOUNT);
            return false;
        }

        $this->account = $account;
        $this->client = null;
        return true;
    }

    public function connect(?string $account = null): bool {
        $this->lastError = '';

        if ($account !== null && !$this->setAccount($account)) {
            return false;
        }

        try {
            $this->client = $this->manager->account($this->account);
            $this->client->connect();

            if ($this->log) {
                $this->log->sysLogContext(__METHOD__." - IMAP connected", [
                    'account' => $this->account,
                    'host' => $this->client->host ?? '',
                    'username' => $this->client->username ?? '',
                ], LogLevel::INFO);
            }

            return true;
        } catch (\Throwable $e) {
            $this->client = null;
            $this->lastError = $e->getMessage();
            if ($this->log) {
                $this->log->sysLogContext(__METHOD__." - IMAP connection failed", [
                    'account' => $this->account,
                    'error' => $this->lastError,
                ], LogLevel::ERROR);
            }
            $this->throwException($this->lastError, self::ERR_CONNECT, $e);
            return false;
        }
    }

    public function disconnect(): bool {
        $this->lastError = '';

        if ($this->client === null) {
            return true;
        }

        try {
            $this->client->disconnect();
            if ($this->log) {
                $this->log->sysLogContext(__METHOD__." - IMAP disconnected", [
                    'account' => $this->account,
                ], LogLevel::INFO);
            }
            return true;
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->throwException($this->lastError, self::ERR_DISCONNECT, $e);
            return false;
        } finally {
            $this->client = null;
        }
    }

    public function reconnect(): bool {
        $this->disconnect();
        return $this->connect();
    }

    public function isConnected(): bool {
        return $this->client !== null && $this->client->isConnected();
    }

    /**
     * @return array<string, mixed>
     */
    public function getClientConfig(): array {
        return $this->clientConfig;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAccountConfig(): array {
        $this->lastError = '';

        try {
            if ($this->manager === null) {
                throw new \RuntimeException('IMAP manager is not initialized');
            }

            return $this->manager->account($this->account)->getAccountConfig();
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->throwException($this->lastError, self::ERR_ACCOUNT_CONFIG, $e);
            return [];
        }
    }

    /**
     * Create a standalone client from ad-hoc account settings.
     *
     * @param array<string, mixed> $accountConfig
     */
    public function makeClient(array $accountConfig): ?Client {
        $this->lastError = '';

        try {
            return $this->manager->make($accountConfig);
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->throwException($this->lastError, self::ERR_CLIENT, $e);
            return null;
        }
    }

    public function getFolder(string $folderName, ?string $delimiter = null, bool $utf7 = false): ?Folder {
        $this->lastError = '';

        try {
            return $this->resolveClient()->getFolder($folderName, $delimiter, $utf7);
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            $this->throwException($this->lastError, self::ERR_FOLDER, $e);
            return null;
        }
    }

    public function getFolders(bool $hierarchical = true, ?string $parentFolder = null, bool $softFail = false): ?FolderCollection {
        $this->lastError = '';

        try {
            return $this->resolveClient()->getFolders($hierarchical, $parentFolder, $softFail);
        } catch (\Throwable $e) {
            $this->lastError = $e->getMessage();
            if ($this->log) {
                $this->log->sysLogContext(__METHOD__." - IMAP folder fetch failed", [
                    'account' => $this->account,
                    'error' => $this->lastError,
                ], LogLevel::ERROR);
            }
            $this->throwException($this->lastError, self::ERR_FOLDERS, $e);
            return null;
        }
    }

    /**
     * @return list<string>
     */
    public function listFolderNames(bool $hierarchical = false): array {
        $folders = $this->getFolders($hierarchical, null, true);
        if ($folders === null) {
            return [];
        }

        $names = [];
        foreach ($folders as $folder) {
            if ($folder instanceof Folder) {
                $names[] = $folder->path;
            }
        }

        return $names;
    }

    protected function resolveClient(bool $connectIfNeeded = true): Client {
        if ($this->manager === null) {
            throw new \RuntimeException('IMAP manager is not initialized');
        }

        if ($this->client === null) {
            $this->client = $this->manager->account($this->account);
        }

        if ($connectIfNeeded && !$this->client->isConnected()) {
            $this->client->connect();
        }

        return $this->client;
    }
}
