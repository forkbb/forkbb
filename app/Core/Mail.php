<?php
/**
 * This file is part of the ForkBB <https://forkbb.org, https://github.com/forkbb>.
 *
 * @copyright (c) Visman <mio.visman@yandex.ru, https://github.com/MioVisman>
 * @license   The MIT License (MIT)
 */

declare(strict_types=1);

namespace ForkBB\Core;

use ArrayObject;
use ForkBB\Core\Container;
use ForkBB\Core\Exceptions\MailException;
use ForkBB\Core\Exceptions\SmtpException;
use function \ForkBB\{e,__};

class Mail
{
    protected string $folder;
    protected string $language;
    protected string $from;
    protected array $to = [];
    protected array $headers = [];
    protected string $message;
    protected string $EOL;
    protected int $maxRecipients = 1;
    protected array $tplHeaders = [
        'Subject'      => true,
        'Content-Type' => true,
    ];
    protected string $response;
    protected ?array $domains = null;
    protected array $senders;
    protected array $protocol = [
        'no'  => '',
        'ssl' => 'ssl://',
        'tls' => 'tls://',
    ];
    protected array $errors;
    protected int $countSent;

    public function __construct(array $senders, string $eol, protected string $pathToFile, protected Container $c) {
        /**
         * sender
         *   'host'      string
         *   'user'      string
         *   'pass'      string
         *   'protocol'  string
         *   'filter'    string
         *   'use'       bool
         **/

        $this->senders = [];

        foreach ($senders as $sender => $set) {
            if (true !== $set['use']) {
                continue;

            } elseif (empty($set['host'])) {
                $eol             = \in_array($eol, ["\r\n", "\n", "\r"], true) ? $eol : \PHP_EOL;
                $hp              = [0 => '', 1 => 0];
                $set['protocol'] = 'no';

            } else {
                $eol = "\r\n";
                $hp  = \explode(':', $set['host'], 2);

                if (
                    empty($hp[1])
                    || ! \is_int($hp[1] + 0)
                    || $hp[1] < 1
                    || $hp[1] > 65535
                ) {
                    $hp[1] = 25;
                }
            }

            $filter = null;

            if (isset($set['filter'][0])) {
                $sign = '!' !== $set['filter'][0];
                $cnds = \array_filter(
                    \array_map('\\trim',
                        \explode(',',
                            \ltrim($set['filter'], '!')
                        )
                    )
                );

                if (! empty($cnds)) {
                    $filter = [
                        'sign' => $sign,
                        'cnds' => $cnds,
                    ];
                }
            }

            $this->senders[] = new ArrayObject([
                'sender'  => $sender,
                'host'    => $this->protocol[$set['protocol']] . $hp[0],
                'port'    => (int) $hp[1],
                'user'    => $set['user'],
                'pass'    => $set['pass'],
                'filter'  => $filter,
                'timeout' => 15,
                'connect' => null,
                'auth'    => 0,
                'log'     => '',
                'ok'      => true,
                'eol'     => $eol,
            ], ArrayObject::ARRAY_AS_PROPS);
        }
    }

    /**
     * Валидация email
     */
    public function valid(mixed $email, bool $strict = false, bool $idna = false): string|false
    {
        if (
            ! \is_string($email)
            || \mb_strlen($email, 'UTF-8') > $this->c->MAX_EMAIL_LENGTH
            || ! \preg_match('%^([^\x00-\x1F]+)@([^\x00-\x1F\s@]++)$%Du', $email, $matches)
        ) {
            return false;
        }

        $local                 = $matches[1];
        $domain = $domainASCII = $matches[2];

        if (
            '[' === $domain[0]
            && ']' === $domain[-1]
        ) {
            if (1 === \strpos($domain, 'IPv6:')) {
                $ip = \substr($domain, 6, -1);

            } else {
                $ip = \substr($domain, 1, -1);
            }

            if (false === \filter_var($ip, \FILTER_VALIDATE_IP)) {
                return false;
            }

        } else {
            $ip = null;

            if (\preg_match('%[\x80-\xFF]%', $domain)) {
                $domainASCII = \idn_to_ascii($domain, 0, \INTL_IDNA_VARIANT_UTS46);
            }
        }

        if (false === \filter_var("{$local}@{$domainASCII}", \FILTER_VALIDATE_EMAIL, \FILTER_FLAG_EMAIL_UNICODE)) {
            return false;
        }

        if (true === $strict) {
            $this->domains ??= include $this->pathToFile;

            $level = $this->c->ErrorHandler->logOnly(\E_WARNING);

            if (\is_string($ip)) {
                $mx = $this->domains[$ip] ?? \checkdnsrr($ip, 'MX'); // ipv6 в пролёте :(

            } else {
                $mx = $this->domains[$domainASCII] ?? \dns_get_record($domainASCII, \DNS_MX);
            }

            $this->c->ErrorHandler->logOnly($level);

            if (empty($mx)) {
                return false;
            }
        }

        return $local . '@' . ($idna ? $domainASCII : $domain);
    }

    /**
     * Устанавливает максимальное кол-во получателей в одном письме
     */
    public function setMaxRecipients(int $max): Mail
    {
        $this->maxRecipients = $max;

        return $this;
    }

    /**
     * Сброс
     */
    public function reset(): Mail
    {
        $this->errors  = [];
        $this->to      = [];
        $this->headers = [
            'MIME-Version'              => '1.0',
            'Content-Transfer-Encoding' => '8bit',
            'Content-Type'              => 'text/plain; charset=UTF-8',
            'X-Mailer'                  => 'ForkBB Mailer',
        ];
        $this->message = '';

        foreach ($this->senders as $set) {
            $set->log = '';
            $set->ok  = true;
        }

        $this->countSent = 0;

        return $this;
    }

    /**
     * Задает тему письма
     */
    public function setSubject(string $subject): Mail
    {
        $this->headers['Subject'] = $this->encodeText(\preg_replace('%[\x00-\x1F]%', '', \trim($subject)));

        return $this;
    }

    /**
     * Добавляет заголовок To
     */
    public function addTo(string|array $email, string $name = ''): Mail
    {
        if (\is_string($email)) {
            $email = \preg_split('%[,\n\r]%', $email, -1, \PREG_SPLIT_NO_EMPTY);
        }

        foreach ($email as $cur) {
            $cur = $this->valid(\trim((string) $cur), false, true);

            if (false !== $cur) {
                $this->to[$cur] = $name;
            }
        }

        return $this;
    }

    /**
     * Задает заголовок To
     */
    public function setTo(array|string $email, string $name = ''): Mail
    {
        $this->to = [];

        return $this->addTo($email, $name);
    }

    /**
     * Возвращает заголовок To (список получателей)
     */
    public function getTo(): array
    {
        return $this->to;
    }

    /**
     * Задает заголовок From
     */
    protected function setFrom(string $email, string $name = ''): bool
    {
        $email = $this->valid($email, false, true);

        if (false === $email) {
            return false;

        } else {
            $this->from            = $email;
            $this->headers['From'] = $this->formatAddress($email, $name);

            return true;
        }
    }

    /**
     * Задает заголовок Reply-To
     */
    public function setReplyTo(string $email, string $name = ''): Mail
    {
        $email = $this->valid($email, false, true);

        if (false !== $email) {
            $this->headers['Reply-To'] = $this->formatAddress($email, $name);
        }

        return $this;
    }

    /**
     * Форматирование адреса
     */
    protected function formatAddress(string $email, ?string $name): string
    {
        if (null === $name) {
            return $email;
        }

        $name = $this->filterName($name);

        if ('' === $name) {
            return $email;

        } else {
            return \sprintf('"%s" <%s>', $this->encodeText($name), $email);
        }
    }

    /**
     * Кодирование заголовка/имени
     */
    protected function encodeText(string $str): string
    {
        if (\preg_match('%[^\x20-\x7F]%', $str)) {
            return '=?UTF-8?B?' . \base64_encode($str) . '?=';

        } else {
            return $str;
        }
    }

    /**
     * Фильтрация имени
     */
    protected function filterName(string $name): string
    {
        return \addcslashes(\preg_replace('%[\x00-\x1F]%', '', \trim($name)), '\\"');
    }

    /**
     * Установка папки для поиска шаблонов писем
     */
    public function setFolder(string $folder): Mail
    {
        $this->folder = $folder;

        return $this;
    }

    /**
     * Установка языка для поиска шаблонов писем
     */
    public function setLanguage(string $language): Mail
    {
        $this->language = $language;

        return $this;
    }

    /**
     * Задает сообщение по шаблону
     */
    public function setTpl(string $tpl, array $data): Mail
    {
        $file = \rtrim($this->folder, '\\/') . '/' . $this->language . '/mail/' . $tpl;

        if (! \is_file($file)) {
            $this->errors[] = "The template isn't found ({$file}).";

            return $this;
        }

        $tpl  = \trim(\file_get_contents($file));
        $data = \array_map(function ($v) {
            return \preg_replace('%({[{!])(?=[a-zA-Z\d])%', '$1 ', (string) $v);
        }, $data);

        foreach ($data as $key => $val) {
            $tpl = \str_replace('{!' . $key . '!}', $val, $tpl);
        }

        if (false !== \strpos($tpl, '{{')) {
            foreach ($data as $key => $val) {
                $tpl = \str_replace('{{' . $key . '}}', e($val), $tpl);
            }
        }

        if (! \preg_match('%^(.+?)(?:\r\n\r\n|\n\n|\r\r)(.+)$%s', $tpl, $matches)) {
            $this->errors[] = "Unknown format template ({$file}).";

            return $this;
        }

        foreach (\preg_split('%\r\n|\n|\r%', $matches[1]) as $line) {
            list($type, $value)  = \array_map('\\trim', \explode(':', $line, 2));

            if (! isset($this->tplHeaders[$type])) {
                $this->errors[] = "Unknown template header: {$type}.";

                return $this;

            } elseif ('' == $value) {
                $this->errors[] = "Empty template header: {$type}.";

                return $this;
            }

            if ('Subject' === $type) {
                $this->setSubject($value);

            } else {
                $this->headers[$type] = \preg_replace('%[\x00-\x1F]%', '', $value);
            }
        }

        return $this->setMessage($matches[2]);
    }

    /**
     * Задает сообщение
     */
    public function setMessage(string $message): Mail
    {
        $this->message = \trim($message);

        return $this;
    }

    /**
     * Подготавливает сообщение к отправке
     */
    protected function preMessage(string $message): string
    {
        return \str_replace("\0", $this->EOL,
            \str_replace(["\r\n", "\n", "\r"], "\0",
                \str_replace("\0", '', \trim($message))
            )
        );
        // wordwrap ($message, 75, $this->EOL, false);
    }

    /**
     * Возвращает массив текущих данных для очереди
     */
    public function getDataForQueue(): array
    {
        return [
            'to'      => $this->to,
            'headers' => $this->headers,
            'message' => $this->message,
//          'max'     => $this->maxRecipients,
        ];
    }

    /**
     * Устанавливает текущие данные из очереди
     */
    protected function setDataFromQueue(array $data): void
    {
        $this->to            = $data['to'];
        $this->headers       = $data['headers'];
        $this->message       = $data['message'];
//      $this->maxRecipients = $data['max'];
    }

    /**
     * Отправляет письмо
     */
    public function send(int|array|null $data = null): bool
    {
        $priority = 5;

        if (\is_int($data)) {
            $priority = $data;

        } elseif (
            true === FORK_CLI
            && ! empty($data)
        ) {
            $this->errors = [];

            $this->setDataFromQueue($data);
        }

        if (empty($this->to)) {
            $this->errors[] = 'No recipient for the email.';

            return false;

        } elseif (! isset($this->headers['Subject'])) {
            $this->errors[] = 'The subject of the email is empty.';

            return false;

        } elseif ('' === \trim($this->message)) {
            $this->errors[] = 'The body of the email is empty.';

            return false;
        }

        $this->headers['Date'] = \gmdate('r');

        if (
            true !== FORK_CLI
            && 1 === $this->c->config->b_email_use_cron
            && true === $this->c->MailQueue->push($this->getDataForQueue(), $priority)
        ) {
            return true;
        }

        if (empty($this->senders)) {
            $this->errors[] = 'The list of senders is empty.';

            return false;
        }

        $count = \count($this->to);

        foreach($this->senders as $set) {
            $this->EOL = $set->eol;

            if (empty($set->host)) {
                $this->mail($set);

            } else {
                $this->smtp($set);
            }

            if (empty($this->to)) { // ???? может while?
                break;
            }
        }

        $this->countSent = $count - \count($this->to);

        return empty($this->to);
    }

    /**
     * Отправка письма через функцию mail
     *
     * @return bool
     */
    protected function mail(ArrayObject $set): bool
    {
        $to = $this->applyFilter($this->to, $set->filter);

        if (empty($to)) {
            return true;

        } elseif (! $this->setFrom($set->sender, $this->c->config->o_board_title)) {
            $set->ok  = false;
            $errors[] = "Bad sender for mail(): {$set->sender}";

            return false;
        }

        $received = [];
        $headers  = $this->headers;
        $subject  = $headers['Subject'];
        $message  = $this->preMessage($this->message);

        unset($headers['Subject']);

        if (
            1 === \count($to)
            || $this->maxRecipients <= 1
        ) {
            foreach ($to as $email => $name) {
                $result = \mail($this->formatAddress($email, $name), $subject, $message, $headers);

                if (true === $result) {
                    $received[$email] = $email;

                } else {
                    break;
                }
            }

        } else {
            $arrArrBcc = \array_chunk($to, $this->maxRecipients, true);

            foreach ($arrArrBcc as $arrBcc) {
                $tmpReceived = [];

                foreach ($arrBcc as $email => &$name) {
                    $name                = $this->formatAddress($email, $name);
                    $tmpReceived[$email] = $email;
                }

                unset($name);

                $headers['Bcc'] = \implode(', ', $arrBcc);
                $result         = \mail($this->from, $subject, $message, $headers);

                if (true === $result) {
                    $received = \array_merge($received, $tmpReceived);

                } else {
                    break;
                }
            }
        }

        $this->to = \array_diff_key($this->to, $received);

        return true === $result;
    }

    /**
     * Отправка письма через smtp
     */
    protected function smtp(ArrayObject $set): bool
    {
        $to = $this->applyFilter($this->to, $set->filter);

        if (empty($to)) {
            return true;

        } elseif (! $this->setFrom($set->sender, $this->c->config->o_board_title)) {
            $set->ok  = false;
            $errors[] = "Bad sender for smtp: {$set->sender}";

            return false;
        }

        $received = [];
        $headers  = $this->strHeaders($this->headers);
        $message  = $this->EOL
            . \str_replace("\n.", "\n..", $this->EOL . $this->preMessage($this->message))
            . $this->EOL
            . '.'
            . $this->EOL;

        try {
            if (false === $set->connect) {
                return false;

            } elseif (null === $set->connect) {
                $level = $this->c->ErrorHandler->logOnly(\E_WARNING);

                $this->toLog($set, 'CONNECT', true);

                $set->connect = \fsockopen($set->host, $set->port, $errno, $errstr, $set->timeout);

                $this->c->ErrorHandler->logOnly($level);

                if (false === $set->connect) {
                    $set->ok        = false;
                    $error          = "Couldn't connect to smtp host \"{$set->host}:{$set->port}\" ({$errno}) ({$errstr}).";
                    $this->errors[] = $error;

                    $this->toLog($set, $error, null);

                    return false;
                }

                \stream_set_timeout($set->connect, $set->timeout);

                $this->smtpData($set, null, ['220']);
            }

            if (
                1 === \count($to)
                || $this->maxRecipients <= 1
            ) {
                $this->smtpHello($set);

                foreach ($to as $email => $name) {
                    $this->smtpData($set, "MAIL FROM:<{$this->from}>", ['250']);
                    $this->smtpData($set, "RCPT TO:<{$email}>", ['250', '251']);
                    $this->smtpData($set, 'DATA', ['354']);

                    $addr = $this->formatAddress($email, $name);

                    $this->smtpData($set,
                        "To: {$addr}{$this->EOL}{$headers}{$message}",
                        ['250'],
                        "To: {$addr}{$this->EOL}{$headers}<email body>",
                    );

                    $received[$email] = $email;
                }

            } else {
                $arrRecipients = \array_chunk($to, $this->maxRecipients, true);

                $this->smtpHello($set);

                foreach ($arrRecipients as $recipients) {
                    $this->smtpData($set, "MAIL FROM:<{$this->from}>", ['250']);

                    $tmpReceived = [];

                    foreach ($recipients as $email => $name) {
                        $this->smtpData($set, "RCPT TO:<{$email}>", ['250', '251']);

                        $tmpReceived[$email] = $email;
                    }

                    $this->smtpData($set, 'DATA', ['354']);
                    $this->smtpData($set,
                        $headers . $message,
                        ['250'],
                        $headers . '<email body>',
                    );

                    $received = \array_merge($received, $tmpReceived);
                }
            }

        } catch (MailException $e) {
            $set->ok        = false;
            $this->errors[] = $e->getMessage();

            $this->toLog($set, $e->getMessage(), null);
        }

        $this->to = \array_diff_key($this->to, $received);

        return empty($this->to);
    }

    /**
     * Фильтрует получателей из $to
     */
    protected function applyFilter(array $to, ?array $filter): array
    {
        if (null === $filter) {
            return $to;

        } else {
            $result = [];

            foreach ($filter['cnds'] as $cnd) {
                $exact = \strpos($cnd, '@') > 0;

                foreach ($to as $mail => $name) {
                    $found = (
                        true === $exact
                        && $mail === $cnd
                    ) || (
                        false === $exact
                        && true === \str_ends_with($mail, $cnd)
                    );

                    if ($found === $filter['sign']) {
                        $result[$mail] = $name;
                    }
                }

                if (! $filter['sign']) {
                    $to     = $result;
                    $result = [];
                }
            }

            return $filter['sign'] ? $result : $to;
        }
    }

    /**
     * Переводит заголовки из массива в строку
     */
    protected function strHeaders(array $headers): string
    {
        foreach ($headers as $key => &$value) {
            $value = $key . ': ' . $value;
        }

        unset($value);

        return \implode($this->EOL, $headers);
    }

    /**
     * Возвращает массив расширений из ответа сервера
     */
    protected function smtpExtn(string $response): array
    {
        $result = [];

        if (\preg_match_all('%250[- ]([0-9A-Z_-]+)(?:[ =]([^\n\r]+))?%', $response, $matches, \PREG_SET_ORDER)) {
            foreach ($matches as $cur) {
                $result[$cur[1]] = $cur[2] ?? '';
            }
        }

        return $result;
    }

    /**
     * Hello SMTP server
     */
    protected function smtpHello(ArrayObject $set): void
    {
        switch ($set->auth) {
            case 1:
                $this->smtpData($set, 'EHLO ' . $this->hostname(), ['250']);

                return;
            case 0:
                if (
                    '' !== $set->user
                    && '' !== $set->pass
                ) {
                    $code = $this->smtpData($set, 'EHLO ' . $this->hostname(), ['250', '500', '501', '502', '550']);

                    if ('250' === $code) {
                        $extn = $this->smtpExtn($this->response);

                        if (
                            isset($extn['STARTTLS'])
                            && \function_exists('\\stream_socket_enable_crypto')
                        ) {
                            $this->smtpData($set, 'STARTTLS', ['220']);

                            $level  = $this->c->ErrorHandler->logOnly(\E_WARNING);
                            $crypto = \stream_socket_enable_crypto(
                                $set->connect,
                                true,
                                \STREAM_CRYPTO_METHOD_TLS_CLIENT
                            );

                            $this->c->ErrorHandler->logOnly($level);

                            if (true !== $crypto) {
                                throw new SmtpException('Failed to enable encryption on the stream using TLS.');
                            }

                            $this->smtpData($set, 'EHLO ' . $this->hostname(), ['250']);

                            $extn = $this->smtpExtn($this->response);
                        }

                        if (isset($extn['AUTH'])) {
                            $methods = \array_flip(\explode(' ', $extn['AUTH']));

                            if (isset($methods['CRAM-MD5'])) {
                                $this->smtpData($set, 'AUTH CRAM-MD5', ['334']);

                                $challenge = \base64_decode(
                                    \trim(
                                        \substr($this->response, 4)
                                    )
                                );
                                $digest    = \hash_hmac('md5', $challenge, $set->pass);
                                $cramMd5   = \base64_encode("{$set->user} {$digest}");

                                $this->smtpData($set, $cramMd5, ['235'], '<HMAC-MD5>');

                                $set->auth = 1;

                                return;

                            } elseif (isset($methods['LOGIN'])) {
                                $this->smtpData($set, 'AUTH LOGIN', ['334']);
                                $this->smtpData($set, \base64_encode($set->user), ['334'], '<Base64(login)>');
                                $this->smtpData($set, \base64_encode($set->pass), ['235'], '<Base64(password)>');

                                $set->auth = 1;

                                return;

                            } elseif (isset($methods['PLAIN'])) {
                                $plain = \base64_encode("\0{$set->user}\0{$set->pass}");

                                $this->smtpData($set, "AUTH PLAIN {$plain}", ['235'], 'AUTH PLAIN <Base64(login password)>');

                                $set->auth = 1;

                                return;

                            } else {
                                throw new SmtpException("Unknown AUTH methods: \"{$extn['AUTH']}\".");
                            }
                        }

                        if (
                            isset($extn['STARTTLS'])
                            && ! isset($extn['AUTH'])
                        ) {
                            if (\function_exists('\\stream_socket_enable_crypto')) {
                                throw new SmtpException("The server \"{$set->host}:{$set->port}\" requires STARTTLS.");

                            } else {
                                throw new SmtpException("The server \"{$set->host}:{$set->port}\" requires STARTTLS, but \stream_socket_enable_crypto() was not found.");
                            }
                        }

                        $set->auth = 1;

                        return;
                    }
                }
            default:
                $set->auth = -1;

                $this->smtpData('HELO ' . $this->hostname(), ['250']);
        }
    }

    /**
     * Отправляет данные на сервер
     * Проверяет ответ
     * Возвращает код ответа
     */
    protected function smtpData(ArrayObject $set, ?string $data, ?array $responseOptions, ?string $logData = null): string
    {
        $level = $this->c->ErrorHandler->logOnly(\E_WARNING);

        if (
            \is_resource($set->connect)
            && null !== $data
        ) {
            $this->toLog($set, $logData ?? $data, true);

            if (false === \fwrite($set->connect, $data . $this->EOL)) {
                $this->c->ErrorHandler->logOnly($level);

                throw new SmtpException('Couldn\'t send data to mail server.');
            }
        }

        $this->response = '';
        $responseCode   = '';

        while (
            \is_resource($set->connect)
            && ! \feof($set->connect)
        ) {
            $get = \fgets($set->connect, 512);

            if (false === $get) {
                $this->c->ErrorHandler->logOnly($level);

                throw new SmtpException('Couldn\'t get mail server response codes.');
            }

            $this->response .= $get;

            if (
                isset($get[3])
                && ' ' === $get[3]
            ) {
                $responseCode = \substr($get, 0, 3);

                break;
            }
        }

        $this->toLog($set, $this->response, false);
        $this->c->ErrorHandler->logOnly($level);

        if (
            null !== $responseOptions
            && ! \in_array($responseCode, $responseOptions, true)
        ) {
            throw new SmtpException("Unable to send email. Response of mail server: \"{$this->response}\"");
        }

        return $responseCode;
    }

    /**
     * Возвращает имя сервера или его ip
     */
    protected function hostname(): string
    {
        $name = $_SERVER['SERVER_NAME'] ?? null;
        $ip   = $_SERVER['SERVER_ADDR'] ?? '';

        if (
            ! $name
            || '' === ($name = \preg_replace('%(?:[\x00-\x1F\x7F]|\xC2[\x80-\x9F])%', '', \trim($name)))
        ) {
            $name = '[127.0.0.1]';

            if (\filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4)) {
                $name = "[{$ip}]";

            } elseif (\filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
                $name = "[IPv6:{$ip}]";
            }
        }

        return $name;
    }

    /**
     * Возвращает список ошибок, которые не были переданы через исключения
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Сохраняет $data в лог $set->log
     */
    protected function toLog(ArrayObject $set, string $data, ?bool $status): void
    {
        if (empty($set->log)) {
            $set->log = "Host: {$set->host}:{$set->port}\n---\n";
        }

        $d = \date('Y-m-d H:i:s');
        $s = match ($status) {
            true    => 'C -> S',
            false   => 'C <- S',
            default => '------',
        };

        $set->log .= "{$d} {$s} {$data}\n";
    }

    /**
     * Вовзращает список логов SMTP
     */
    public function getLogs(bool $onlyBad = false): array
    {
        $result = [];

        foreach ($this->senders as $set) {
            if (
                empty($set->log)
                || (
                    true === $onlyBad
                    && false !== $set->ok
                )
            ) {
                continue;
            }

            $result[$set->sender] = $set->log;
        }

        return $result;
    }

    /**
     * Возвращает количество отправленных писем
     */
    public function countSent(): int
    {
        return $this->countSent;
    }

    /**
     * Завершает сеанс smtp
     */
    public function __destruct()
    {
        foreach($this->senders as $set) {
            if (\is_resource($set->connect)) {
                try {
                    $this->smtpData($set, 'QUIT', null);

                } catch (MailException $e) {
                    //????
                }

                \fclose($set->connect);
            }
        }
    }
}
