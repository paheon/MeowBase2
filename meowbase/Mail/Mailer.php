<?php
/**
 * Mailer.php - PHPMailer wrapper for outbound mail
 *
 * Configures SMTP / Sendmail / mail(), addresses, subject, HTML/alt body, and
 * attachments. send() delivers immediately unless async is set: then it
 * fireAndForget()s a mail.send envelope via QueueDispatcher. loadFromPayload /
 * sendFromPayload rebuild a message from queued data (MailSendHandler).
 * emailValidate / getValidAddr check addresses. Uses ErrorCtrl.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\Mail
 */
namespace Paheon\MeowBase2\Mail;

use Paheon\MeowBase2\Queue\QueueDispatcher;
use Paheon\MeowBase2\Trait\PropertyCtrl;
use Paheon\MeowBase2\Trait\ErrorCtrl;
use Paheon\MeowBase2\SysLog\SysLog;
use PHPMailer\PHPMailer\PHPMailer;
use Psr\Log\LogLevel;

// One outbound message. send() delivers now, or queues mail.send when async is set.
class Mailer {

    use PropertyCtrl;
    use ErrorCtrl;


    public const ERR_ADDRESS = 3;
    public const ERR_ATTACHMENT = 4;
    public const ERR_QUEUE = 5;
    public const ERR_MODE = 6;
    public const ERR_SEND = 7;

    
    const MODE_MAIL = "mail";
    const MODE_SMTP = "smtp";
    const MODE_SENDMAIL = "sendmail";
    const MODE_QMAIL = "qmail";
    const QUEUE_TYPE_SEND = 'mail.send';
    
    // Member variables //
    protected ?PHPMailer    $mailer = null;
    protected ?SysLog       $logger = null;
    protected ?QueueDispatcher $dispatcher = null;
    protected string        $spoolPath = "";
    protected string        $logPath = "";
    protected string        $logPrefix = "";
    protected string        $mode = self::MODE_MAIL;
    protected bool          $async = false;
    protected bool          $checkDNS = false;
    protected bool          $useHTML = true;
    protected array         $embeddedImages = [];  // Store embedded images information
    protected array         $attachments = [];      // Store attachment information
    protected array         $stringAttachments = []; // Store string attachment information

    // Constructor //
    /**
     * Creates a PHPMailer instance, applies $config, and opens a SysLog when logPath is set.
     * Marks mailer, logger, dispatcher, mode, and attachment fields as write-denied.
     */
    public function __construct(array $config = []) {
        $this->denyWrite = array_merge($this->denyWrite, [ 'mailer', 'logger', 'dispatcher', "mode", "headers", 'attachments', 'SMTP', 'stringAttachments', 'attachments', 'embeddedImages' ]);
        $this->denyRead = array_merge($this->denyRead, [ 'config' ]);
        if (isset($config['exceptions'])) $this->useException = $config['exceptions'];
        $this->mailer = new PHPMailer($this->useException);
        $this->setConfig($config);
        
        // Initialize logger if logPath is set
        if (!empty($this->logPath)) {
            $options = [];
            if (!empty($this->logPrefix)) {
                $options['prefix'] = $this->logPrefix;
            }
            $this->logger = new SysLog($this->logPath, LogLevel::DEBUG, $options);
        }
    }

    // Reset PHPMailer //
    /**
     * Clears recipients, reply-to, custom headers, and PHPMailer attachments.
     * From, subject, body, and stored attachment lists are kept only when the matching flag is true.
     */
    public function reset(bool $keepFrom = false, bool $keepSubject = false, bool $keepBody = false, bool $keepAttachments = false):void {
        $this->mailer->clearAddresses();
        $this->mailer->clearAllRecipients();
        $this->mailer->clearCCs();
        $this->mailer->clearBCCs();
        $this->mailer->clearReplyTos();
        $this->mailer->clearCustomHeaders();
        $this->mailer->clearAttachments();
        if (!$keepFrom) {
            $this->mailer->From = '';
            $this->mailer->FromName = '';
        }
        if (!$keepSubject) {
            $this->mailer->Subject = '';
        }
        if (!$keepBody) {
            $this->mailer->Body = '';
            $this->mailer->AltBody = '';
        }
        if (!$keepAttachments) {
            $this->mailer->clearAttachments();
            $this->attachments = [];
            $this->stringAttachments = [];
            $this->embeddedImages = [];  
        }
    }

    // Setters //

    // Set Mailer Config //
    /**
     * Applies SMTP and local mailer settings from $setting.
     * Enables SMTP auth when username is set and auth is omitted; mode, async, and DNS-check flags are stored on this object.
     */
    public function setConfig(array $setting = []):void {
        // PHPMailer settings //
        if (isset($setting['host'])) $this->mailer->Host = $setting['host'];
        if (isset($setting['port'])) $this->mailer->Port = $setting['port'];
        if (isset($setting['username'])) $this->mailer->Username = $setting['username'];
        if (isset($setting['password'])) $this->mailer->Password = $setting['password'];
        if (isset($setting['encryption'])) $this->mailer->SMTPSecure = $setting['encryption'];
        if (isset($setting['auth'])) {
            $this->mailer->SMTPAuth = (bool)$setting['auth'];
        } elseif (!empty($setting['username'])) {
            $this->mailer->SMTPAuth = true;
        }
        if (isset($setting['helo'])) $this->mailer->Helo = $setting['helo'];
        if (isset($setting['hello']) && !isset($setting['helo'])) $this->mailer->Helo = $setting['hello'];
        if (isset($setting['debug'])) $this->mailer->SMTPDebug = $setting['debug'];
        if (isset($setting['autoTLS'])) $this->mailer->SMTPAutoTLS = $setting['autoTLS'];
        if (isset($setting['timeout'])) $this->mailer->Timeout = $setting['timeout'];
        if (isset($setting['keepalive'])) $this->mailer->SMTPKeepAlive = $setting['keepalive'];

        // Local settings //
        if (isset($setting['spoolPath'])) $this->spoolPath = $setting['spoolPath'];
        if (isset($setting['logPath'])) $this->logPath = $setting['logPath'];
        if (isset($setting['logPrefix'])) $this->logPrefix = $setting['logPrefix'];
        if (isset($setting['mode'])) $this->setMode($setting['mode']);
        if (isset($setting['async'])) $this->async = $setting['async'];
        if (isset($setting['checkDNS'])) $this->checkDNS = $setting['checkDNS'];
    }    

    /**
     * Switches the transport to mail, smtp, sendmail, or qmail and updates PHPMailer.
     * Returns false and falls back to mail() when $mode is not one of those values.
     */
    public function setMode(string $mode):bool {
        $this->lastError = "";
        if (in_array($mode, [self::MODE_MAIL, self::MODE_SMTP, self::MODE_SENDMAIL, self::MODE_QMAIL])) {
            $this->mode = $mode;
            if ($this->mode == self::MODE_MAIL) {
                $this->mailer->isMail();
            } else if ($this->mode == self::MODE_SMTP) {
                $this->mailer->isSMTP();
            } else if ($this->mode == self::MODE_SENDMAIL) {
                $this->mailer->isSendmail();
            } else if ($this->mode == self::MODE_QMAIL) {
                $this->mailer->isQmail();
            }
        } else {            
            $this->mailer->isMail();
            $this->lastError = "Invalid mode: $mode, using default mode: " . self::MODE_MAIL;
            $this->throwException($this->lastError, self::ERR_MODE);
            return false;
        }
        return true;
    }

    // Set To Address //
    /**
     * Replaces the To list with $address (email => name). Existing To recipients are cleared first.
     */
    public function setTo(array $address):void {
        $this->addAddress("to", $address, false);
    }

    // Set CC Address //
    /**
     * Replaces the CC list with $address (email => name). Existing CC recipients are cleared first.
     */
    public function setCC(array $address):void {
        $this->addAddress("cc", $address, false);
    }

    // Set BCC Address //
    /**
     * Replaces the BCC list with $address (email => name). Existing BCC recipients are cleared first.
     */
    public function setBCC(array $address):void {
        $this->addAddress("bcc", $address, false);
    }

    // Set Reply To Address //
    /**
     * Replaces the Reply-To list with $address (email => name). Existing Reply-To addresses are cleared first.
     */
    public function setReplyTo(array $address):void {
        $this->addAddress("replyto", $address, false);
    }

    // Set From Address //
    /**
     * Sets the From address from the first email => name pair in $address and also sets PHPMailer Sender.
     */
    public function setFrom(array $address):void {
        $this->addAddress("from", $address, false);
    }

    // Mail Email Subject //
    /**
     * Sets the message subject on the underlying PHPMailer.
     */
    public function setSubject(string $subject = ""):void {
        $this->mailer->Subject = $subject;
    }

    // Mail Email Body //
    /**
     * Sets the message body and whether it is HTML. Stores $isHtml on this object and sets AltBody when $altBody is non-empty.
     */
    public function setBody(string $body, bool $isHtml = true, string $altBody = ""):void {
        $this->mailer->Body = $body;
        $this->mailer->isHTML($isHtml);
        $this->useHTML = $isHtml;
        if ($altBody) {
            $this->mailer->AltBody = $altBody;
        }
    }

    /**
     * Sets the plain-text alternative body used when the main body is HTML.
     */
    public function setAltBody(string $altBody):void {
        $this->mailer->AltBody = $altBody;
    }

    // Add Address //
    // Type : to, cc, bcc, from, replyto
    // Address Format : ["email1" => "name1", "email2" => "name2", ... ]
    /**
     * Adds or replaces addresses of $type (to, cc, bcc, from, replyto). Map is email => name.
     * When $add is false, existing recipients of that type are cleared first. From uses only the first pair and sets Sender.
     * Returns false on PHPMailer or validation failure.
     */
    public function addAddress(string $type, array $address, bool $add = true):bool {
        $this->lastError = "";
        $type = strtolower($type);
        $success = true;
        try {
            if ($type == "to") {
                foreach($address as $email => $name) {
                    if (!$add) $this->mailer->clearAddresses();
                    $this->mailer->addAddress($email, $name);
                }
            } else if ($type == "from") {
                foreach($address as $email => $name) {
                    if (!$this->mailer->setFrom((string)$email, (string)$name, true)) {
                        $this->lastError = $this->mailer->ErrorInfo !== ''
                            ? $this->mailer->ErrorInfo
                            : "Invalid From address: $email";
                        $this->throwException($this->lastError, self::ERR_ADDRESS);
                        return false;
                    }
                    $this->mailer->Sender = (string)$email;
                    break;
                }
            } else if ($type == "cc") {
                foreach($address as $email => $name) {
                    if (!$add) $this->mailer->clearCCs();
                    $this->mailer->addCC($email, $name);
                }
            } else if ($type == "bcc") {
                foreach($address as $email => $name) {
                    if (!$add) $this->mailer->clearBCCs();
                    $this->mailer->addBCC($email, $name);
                }
            } else if ($type == "replyto") {
                foreach($address as $email => $name) {
                    if (!$add) $this->mailer->clearReplyTos();
                    $this->mailer->addReplyTo($email, $name);
                }
            }
        } catch (\Exception $e) {
            $success = false;
            $this->lastError = $e->getMessage();
            $this->throwException($this->lastError, self::ERR_ADDRESS);
        }
        return $success;
    }

    // Add Attachment //
    /**
     * Attaches a file from $path and records the attachment metadata for later queue payloads.
     * Returns true when PHPMailer accepted the file; false on failure.
     */
    public function addAttachment(string $path, string $name = '', string $encoding = PHPMailer::ENCODING_BASE64, string $type = '', string $disposition = 'attachment'): bool {
        $this->lastError = "";
        try {
            $result = $this->mailer->addAttachment($path, $name, $encoding, $type, $disposition);
            if ($result) {
                // Store attachment information
                $this->attachments[] = [
                    'path' => $path,
                    'name' => $name,
                    'encoding' => $encoding,
                    'type' => $type,
                    'disposition' => $disposition
                ];
            }
            return $result;
        } catch (\Exception $e) {
            $this->lastError = $e->getMessage();
            $this->throwException($this->lastError, self::ERR_ATTACHMENT);
            return false;
        }
    }

    // Add String Attachment //
    /**
     * Attaches in-memory $string as $filename and stores the payload for queue rebuilds.
     * Returns false only when PHPMailer throws; a false result from PHPMailer still returns true.
     */
    public function addStringAttachment(string $string, string $filename, string $encoding = PHPMailer::ENCODING_BASE64, string $type = '', string $disposition = 'attachment'): bool {
        $this->lastError = "";
        try {
            $result = $this->mailer->addStringAttachment($string, $filename, $encoding, $type, $disposition);
            if ($result) {
                // Store embedded image information
                $this->stringAttachments[] = [
                    'string' => $string,
                    'filename' => $filename,
                    'encoding' => $encoding,
                    'type' => $type,
                    'disposition' => $disposition
                ];
            }
        } catch (\Exception $e) {
            $this->lastError = $e->getMessage();
            $this->throwException($this->lastError, self::ERR_ATTACHMENT);
            return false;
        }
        return true;
    }

    // Add Embedded Attachment //
    /**
     * Embeds an image from $path under Content-ID $cid for HTML bodies and records the metadata.
     * Returns true when PHPMailer accepted the image; false on failure.
     */
    public function addEmbeddedImage(string $path, string $cid, string $name = '', string $encoding = PHPMailer::ENCODING_BASE64, string $type = '', string $disposition = 'inline'): bool {
        $this->lastError = "";
        $result = false;
        try {
            $result = $this->mailer->addEmbeddedImage($path, $cid, $name, $encoding, $type, $disposition);
            if ($result) {
                // Store embedded image information
                $this->embeddedImages[] = [
                    'path' => $path,
                    'cid' => $cid,
                    'name' => $name,
                    'encoding' => $encoding,
                    'type' => $type,
                    'disposition' => $disposition
                ];
            }
        } catch (\Exception $e) {
            $this->lastError = $e->getMessage();
            $this->throwException($this->lastError, self::ERR_ATTACHMENT);
            return false;
        }
        return $result;
    }


    // Getters //

    // Get Email Addresses //
    /**
     * Returns To recipients as email => display name. Missing names become empty strings.
     */
    public function getTo():array {
        $addrList = $this->mailer->getToAddresses();
        $result = [];
        foreach ($addrList as $addr) {
            $result[$addr[0]] = $addr[1] ?? "";
        }
        return $result;
    }

    /**
     * Returns CC recipients as email => display name. Missing names become empty strings.
     */
    public function getCC():array {
        $addrList = $this->mailer->getCCAddresses();
        $result = [];
        foreach ($addrList as $addr) {
            $result[$addr[0]] = $addr[1] ?? "";
        }
        return $result;
    }

    /**
     * Returns BCC recipients as email => display name. Missing names become empty strings.
     */
    public function getBCC():array {
        $addrList = $this->mailer->getBCCAddresses();
        $result = [];
        foreach ($addrList as $addr) {
            $result[$addr[0]] = $addr[1] ?? "";
        }
        return $result;
    }   

    /**
     * Returns Reply-To addresses as email => display name. Missing names become empty strings.
     */
    public function getReplyTo():array {
        $addrList = $this->mailer->getReplyToAddresses( );
        $result = [];
        foreach ($addrList as $addr) {
            $result[$addr[0]] = $addr[1] ?? "";
        }
        return $result;
    }   

    /**
     * Returns the From address as email => name, or an empty array when From is unset.
     */
    public function getFrom():array {
        if (empty($this->mailer->From)) {
            return [];
        }
        return [ $this->mailer->From => $this->mailer->FromName ];
    }

    /**
     * Returns the current message subject.
     */
    public function getSubject():string {
        return $this->mailer->Subject;
    }

    /**
     * Returns the current message body.
     */
    public function getBody():string {
        return $this->mailer->Body;
    }

    /**
     * Returns the current plain-text alternative body.
     */
    public function getAltBody():string {
        return $this->mailer->AltBody;
    }   

    /**
     * Returns PHPMailer's attachment list, including files, string attachments, and embedded images.
     */
    public function getAttachments():array {
        return $this->mailer->getAttachments();
    }       

    /**
     * Returns the MIME header block PHPMailer would send for the current message.
     */
    public function getHeaders():string {
        return $this->mailer->getMailMIME();
    }   
    
    /**
     * Returns the current transport settings: mode, host, port, username, password, encryption, auth, HELO, and debug level.
     * The array includes the live SMTP password from PHPMailer.
     */
    public function getSMTP():array {
        return [
            'mode' => $this->mode,
            'host' => $this->mailer->Host,
            'port' => $this->mailer->Port,
            'username' => $this->mailer->Username,
            'password' => $this->mailer->Password,
            'encryption' => $this->mailer->SMTPSecure,
            'auth' => $this->mailer->SMTPAuth,
            'helo' => $this->mailer->Helo,
            'debug' => $this->mailer->SMTPDebug
        ];
    }   

    // Single Email Validate //
    /**
     * Returns true when $email passes PHPMailer address validation.
     * When $checkDNS is true, also requires an MX record for the domain (slow). Sets lastError on failure.
     */
    public function emailValidate(string $email, bool $checkDNS = false):bool {
        $this->lastError = "";
        if (!PHPMailer::validateAddress($email)) { // !filter_var($email, FILTER_VALIDATE_EMAIL)
            $this->lastError = "Invalid email address: $email";
            return false;
        }
        if ($checkDNS) {
            // Check if the domain exists (slow operation) //
            $domain = explode('@', $email);
            if (!checkdnsrr($domain[1], 'MX')) {
                $this->lastError = "Domain '".$domain[1]."' does not exist!";
                return false;
            }
        }
        return true;
    }

    // Get Valid Email address //
    // String Format : getValidAddr("email", "name");
    // Array Format : getValidAddr(["email1" => "name1", "email2" => "name2", ... ])
    /**
     * Filters $address to entries that pass emailValidate. A string address is treated as one email with $name.
     * Temporarily disables exceptions so invalid addresses are skipped rather than thrown. Returns email => name.
     */
    public function getValidAddr(array|string $address, string $name = "", bool $checkDNS = false):array {
        $this->lastError = "";
        $validAddr = [];
        if (!is_array($address)) $address = [$address => $name];

        // Disable exception //
        $prevException = $this->useException;
        $this->useException = false;

        // Check each address //
        foreach ($address as $emailAddr => $name) {
            if ($this->emailValidate($emailAddr, $checkDNS)) {
                $validAddr[$emailAddr] = $name;
            }
        }
        // Restore exception //
        $this->useException = $prevException;

        return $validAddr;
    }

    /**
     * Stores the queue dispatcher used when async send is enabled. Pass null to clear it.
     */
    public function setDispatcher(?QueueDispatcher $dispatcher): void {
        $this->dispatcher = $dispatcher;
    }

    /**
     * Builds a serializable snapshot of SMTP settings, addresses, bodies, headers, and stored attachments for mail.send.
     *
     * @return array<string, mixed>
     */
    protected function buildEmailPayload(): array {
        return [
            'smtp' => $this->getSMTP(),
            'from' => $this->getFrom(),
            'to' => $this->getTo(),
            'cc' => $this->getCC(),
            'bcc' => $this->getBCC(),
            'replyTo' => $this->getReplyTo(),
            'subject' => $this->getSubject(),
            'body' => $this->getBody(),
            'altBody' => $this->getAltBody(),
            'timestamp' => time(),
            'headers' => $this->getHeaders(),
            'useHTML' => $this->useHTML,
            'attachments' => $this->attachments,
            'embeddedImages' => $this->embeddedImages,
            'stringAttachments' => $this->stringAttachments,
        ];
    }

    /**
     * Resets the message and rebuilds SMTP, addresses, bodies, and attachments from a queued payload.
     *
     * @param array<string, mixed> $emailData
     */
    public function loadFromPayload(array $emailData): void {
        $this->reset();

        if (isset($emailData['smtp']) && is_array($emailData['smtp'])) {
            $this->setConfig($emailData['smtp']);
        }
        if (isset($emailData['from']) && is_array($emailData['from'])) {
            $this->addAddress('from', $emailData['from']);
        }
        if (isset($emailData['to']) && is_array($emailData['to'])) {
            $this->addAddress('to', $emailData['to']);
        }
        if (isset($emailData['cc']) && is_array($emailData['cc'])) {
            $this->addAddress('cc', $emailData['cc']);
        }
        if (isset($emailData['bcc']) && is_array($emailData['bcc'])) {
            $this->addAddress('bcc', $emailData['bcc']);
        }
        if (isset($emailData['replyTo']) && is_array($emailData['replyTo'])) {
            $this->addAddress('replyto', $emailData['replyTo']);
        }

        $this->setSubject((string)($emailData['subject'] ?? ''));
        $this->setBody(
            (string)($emailData['body'] ?? ''),
            (bool)($emailData['useHTML'] ?? true),
            (string)($emailData['altBody'] ?? '')
        );

        if (isset($emailData['attachments']) && is_array($emailData['attachments'])) {
            foreach ($emailData['attachments'] as $attachment) {
                if (!is_array($attachment)) {
                    continue;
                }
                $this->addAttachment(
                    (string)($attachment['path'] ?? ''),
                    (string)($attachment['name'] ?? ''),
                    (string)($attachment['encoding'] ?? PHPMailer::ENCODING_BASE64),
                    (string)($attachment['type'] ?? ''),
                    (string)($attachment['disposition'] ?? 'attachment')
                );
            }
        }

        if (isset($emailData['stringAttachments']) && is_array($emailData['stringAttachments'])) {
            foreach ($emailData['stringAttachments'] as $attachment) {
                if (!is_array($attachment)) {
                    continue;
                }
                $this->addStringAttachment(
                    (string)($attachment['string'] ?? ''),
                    (string)($attachment['filename'] ?? ''),
                    (string)($attachment['encoding'] ?? PHPMailer::ENCODING_BASE64),
                    (string)($attachment['type'] ?? ''),
                    (string)($attachment['disposition'] ?? 'attachment')
                );
            }
        }

        if (isset($emailData['embeddedImages']) && is_array($emailData['embeddedImages'])) {
            foreach ($emailData['embeddedImages'] as $image) {
                if (!is_array($image)) {
                    continue;
                }
                $this->addEmbeddedImage(
                    (string)($image['path'] ?? ''),
                    (string)($image['cid'] ?? ''),
                    (string)($image['name'] ?? ''),
                    (string)($image['encoding'] ?? PHPMailer::ENCODING_BASE64),
                    (string)($image['type'] ?? ''),
                    (string)($image['disposition'] ?? 'inline')
                );
            }
        }
    }

    /**
     * Loads $emailData and sends immediately, forcing async off for this call, then restores the previous async flag.
     *
     * @param array<string, mixed> $emailData
     */
    public function sendFromPayload(array $emailData): bool {
        $this->loadFromPayload($emailData);
        $prevAsync = $this->async;
        $this->async = false;

        try {
            return (bool)$this->send();
        } finally {
            $this->async = $prevAsync;
        }
    }

    /**
     * Queues the current message as a fire-and-forget mail.send job.
     * Requires a dispatcher plus From and To. Returns true when the envelope was accepted.
     */
    protected function dispatchToQueue(): bool {
        $this->lastError = "";
        if ($this->dispatcher === null) {
            $this->lastError = "Queue dispatcher not set for async mail";
            $this->throwException($this->lastError, self::ERR_QUEUE);
            return false;
        }

        try {
            $emailData = $this->buildEmailPayload();
            if ($emailData['from'] === [] || $emailData['to'] === []) {
                $this->lastError = "Cannot queue mail.send without From and To";
                $this->throwException($this->lastError, self::ERR_QUEUE);
                return false;
            }
            $this->dispatcher->fireAndForget(
                self::QUEUE_TYPE_SEND,
                'mailer',
                ['email' => $emailData]
            );

            if ($this->logger) {
                $this->logger->sysLogContext(__METHOD__." - Email queued via Queue fire-and-forget", [
                    'type' => self::QUEUE_TYPE_SEND,
                    'to' => $this->getTo(),
                    'from' => $this->getFrom(),
                    'subject' => $this->getSubject(),
                ], LogLevel::INFO);
            }

            return true;
        } catch (\Exception $e) {
            $this->lastError = $e->getMessage();
            $this->throwException($this->lastError, self::ERR_MODE);
            return false;
        }
    }

    // Send Mail //
    /**
     * Delivers the message now, or queues it when async is enabled.
     * Returns true on success; false on queue, transport, or exception failure. Logs success and errors when a logger is set.
     */
    public function send() {
        $this->lastError = "";
        try {
            if ($this->async) {
                return $this->dispatchToQueue();
            }
            if (!$this->mailer->send()) {
                $this->lastError = $this->mailer->ErrorInfo;
                if ($this->logger) {
                    $this->logger->sysLogContext(__METHOD__." - Failed to send email", [
                        'error' => $this->lastError,
                        'to' => $this->getTo(),
                        'from' => $this->getFrom(),
                        'subject' => $this->getSubject(),
                    ], LogLevel::ERROR);
                }
                $this->throwException($this->lastError, self::ERR_SEND);
                return false;
            }

            if ($this->logger) {
                $this->logger->sysLogContext(__METHOD__." - Email sent successfully", [
                    'to' => $this->getTo(),
                    'from' => $this->getFrom(),
                    'subject' => $this->getSubject(),
                ], LogLevel::INFO);
            }
            return true;

        } catch (\Exception $e) {

            $this->lastError = $e->getMessage();
            if ($this->logger) {
                $this->logger->sysLogContext(__METHOD__." - Exception while sending email", [
                    'error' => $this->lastError,
                    'subject' => $this->getSubject(),
                    'to' => $this->getTo()
                ], LogLevel::ERROR);
            }
            $this->throwException($this->lastError, self::ERR_SEND);
            return false;

        }
    }

}

