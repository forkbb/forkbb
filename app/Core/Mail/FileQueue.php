<?php
/**
 * This file is part of the ForkBB <https://forkbb.org, https://github.com/forkbb>.
 *
 * @copyright (c) Visman <mio.visman@yandex.ru, https://github.com/MioVisman>
 * @license   The MIT License (MIT)
 */

declare(strict_types=1);

namespace ForkBB\Core\Mail;

use ForkBB\Core\Container;
use InvalidArgumentException;
use RuntimeException;

class FileQueue
{
    /**
     * Директория заданий на отправку
     */
    protected string $path;

    /**
     * Ресурс для блокировки
     */
    protected $lock;

    public function __construct(string $path, protected Container $c)
    {
        $path = \rtrim($path, '\\/');

        if (empty($path)) {
            throw new InvalidArgumentException('Mail directory unset');

        } elseif (! \is_dir($path)) {
            throw new RuntimeException("Not a directory: {$path}");

        } elseif (! \is_writable($path)) {
            throw new RuntimeException("No write access to directory: {$path}");
        }

        $this->path = $path;
    }

    /**
     * Добавляет элемент в очередь
     */
    public function push(array $data, int $priority = 5): bool
    {
        $priority = 9 - \min(\max(0, $priority), 9);

        do {
            $file = $this->path . '/job' . $priority . \str_replace('.', '', (string) \microtime(true)) . '.data';
        } while (\file_exists($file));

        return false !== \file_put_contents($file, \json_encode($data, FORK_JSON_ENCODE), \LOCK_EX);
    }

    /**
     * Выполняет существующие задания
     */
    public function execute(int &$completed, int &$failed): bool
    {
        if (false === $this->lock()) {
            return false;
        }

        foreach ($this->getIdList() as $file) {
            $data = \file_get_contents("{$this->path}/{$file}");

            if (empty($data)) {
                continue;
            }

            $data   = \json_decode($data, true, 512, \JSON_THROW_ON_ERROR);
            $result = $this->c->Mail->send($data);
            $errors = $this->c->Mail->getErrors();

            if (true === $result) {
                ++$completed;

                if (! empty($errors)) {
                   $this->c->Log->warning('MailQueue: Email(s) sent, but there are errors', [
                        'errors'  => $errors,
                        'logs'    => $this->c->Mail->getLogs(true),
                        'headers' => false,
                    ]);
                }

                \unlink("{$this->path}/{$file}");

            } else {
                ++$failed;

                $this->c->Log->error('MailQueue: Email(s) not sent', [
                    'to'      => $this->c->Mail->getTo(),
                    'errors'  => $errors,
                    'logs'    => $this->c->Mail->getLogs(true),
                    'headers' => false,
                ]);

                // замена задачи (оставить только неотправленных получателей)
                if ($this->c->Mail->countSent() > 0) {
                    $priority = 9 - $file[3];

                    if (true === $this->push($this->c->Mail->getDataForQueue(), $priority)) {
                        \unlink("{$this->path}/{$file}");
                    }
                }
            }
        }

        $this->unlock();

        return true;
    }

    /**
     * Возвращает список файлов с заданиями
     */
    public function getIdList(): array
    {
        $result = [];

        if ($dh = \opendir($this->path)) {
            while (false !== ($file = \readdir($dh))) {
                if (
                    \preg_match('%^job.+\.data$%', $file, $matches)
                    && \is_file("{$this->path}/{$file}")
                ) {
                    $result[] = $file;
                }
            }

            \closedir($dh);
            \natsort($result);
        }

        return $result;
    }

    /**
     * Пытается получить блокировку
     */
    protected function lock(): bool
    {
        $this->lock = \fopen("{$this->path}/lock.file", 'c');

        return $this->lock && \flock($this->lock, \LOCK_EX | \LOCK_NB);
    }

    /**
     * Снимает блокировку
     */
    protected function unlock(): bool
    {
        return $this->lock && \fclose($this->lock);
    }
}
