<?php
/**
 * This file is part of the ForkBB <https://forkbb.org, https://github.com/forkbb>.
 *
 * @copyright (c) Visman <mio.visman@yandex.ru, https://github.com/MioVisman>
 * @license   The MIT License (MIT)
 */

declare(strict_types=1);

namespace ForkBB\Models\Post;

use ForkBB\Models\DataModel;
use ForkBB\Models\Forum\Forum;
use ForkBB\Models\Topic\Topic;
use ForkBB\Models\User\User;
use RuntimeException;

class Post extends DataModel
{
    /**
     * Ключ модели для контейнера
     */
    protected string $cKey = 'Post';

    /**
     * Получение родительской темы
     */
    protected function getparent(): ?Topic
    {
        if ($this->topic_id < 1) {
            throw new RuntimeException('Parent is not defined');
        }

        $topic = $this->c->topics->load($this->topic_id);

        if (
            ! $topic instanceof Topic
            || $topic->moved_to
            || ! $topic->parent instanceof Forum
        ) {
            return null;

        } else {
            return $topic;
        }
    }

    /**
     * Ссылка на сообщение
     */
    protected function getlink(): string
    {
        return $this->c->Router->link(
            'ViewPost',
            [
                'id' => $this->id,
            ]
        );
    }

    /**
     * Автор сообщения
     */
    protected function getuser(): User
    {
        if (
            $this->poster_id < 1
            || ! ($user = $this->c->users->load($this->poster_id)) instanceof User
        ) {
            $user = $this->c->users->guest([
                'username' => $this->poster,
                'email'    => $this->poster_email,
            ]);
        }

        if (! $user instanceof User) {
            throw new RuntimeException("No user data in post number {$this->id}");
        }

        return $user;
    }

    /**
     * Статус возможности сигналить на сообщение
     */
    protected function getcanReport(): bool
    {
        return ! $this->c->user->isAdmin && ! $this->c->user->isGuest;
    }

    /**
     * Ссылка на страницу отправки сигнала
     */
    protected function getlinkReport(): string
    {
        return $this->c->Router->link(
            'ReportPost',
            [
                'id' => $this->id,
            ]
        );
    }

    /**
     * Статус возможности удаления
     */
    protected function getcanDelete(): bool
    {
        if ($this->c->user->isAdmin) {
            return true;

        } elseif (
            $this->c->user->isGuest
            || isset($this->c->admins->list[$this->poster_id]) // ???? или юзера проверять?
        ) {
            return false;

        } elseif (
            $this->parent->topicModLvlCurUser > 1
            || (
                $this->parent->topicModLvlCurUser > 0
                && $this->id !== $this->parent->first_post_id
            )
        ) {
            return true;

        } elseif (0 !== $this->parent->closed) {
            return false;
        }

        return $this->user->id === $this->c->user->id
            && (
                (
                    $this->id === $this->parent->first_post_id
                    && 1 === $this->c->user->g_delete_topics
                )
                || (
                    $this->id !== $this->parent->first_post_id
                    && 1 === $this->c->user->g_delete_posts
                )
            )
            && (
                0 === $this->c->user->g_deledit_interval
                || 1 === $this->edit_post
                || \time() - $this->posted < $this->c->user->g_deledit_interval
            );
    }

    /**
     * Ссылка на страницу удаления
     */
    protected function getlinkDelete(): string
    {
        return $this->c->Router->link(
            'DeletePost',
            [
                'id' => $this->id,
            ]
        );
    }

    /**
     * Статус возможности редактирования
     */
    protected function getcanEdit(): bool
    {
        if ($this->c->user->isAdmin) {
            return true;

        } elseif (
            $this->c->user->isGuest
            || isset($this->c->admins->list[$this->poster_id]) // ???? или юзера проверять?
        ) {
            return false;

        } elseif ($this->parent->topicModLvlCurUser > 0) {
            return true;
        }

        $ownPost   = $this->user->id === $this->c->user->id;
        $openTopic = 0 === $this->parent->closed;

        if ($this->parent->poster_id === $this->c->user->id) {
            $tsRules = $this->parent->ts_rules ?: $this->parent->parent->ts_rules;

            if ($tsRules > 1) {
                $canECT = 6 === $tsRules || 7 === $tsRules;            // редакт. закрытый топик
                $canEAP = 3 === $tsRules || 7 === $tsRules;            // редакт. все свои посты
                $canEFP = $canEAP || 2 === $tsRules || 6 === $tsRules; // редакт. первый пост

                if (
                    $ownPost
                    && (
                        $canECT
                        || $openTopic
                    )
                    && (
                        $canEAP
                        || (
                            $canEFP
                            && $this->id === $this->parent->first_post_id
                        )
                    )
                ) {
                    return true;
                }
            }
        }

        return $ownPost
            && $openTopic
            && 1 === $this->c->user->g_edit_posts
            && (
                0 === $this->c->user->g_deledit_interval
                || 1 === $this->edit_post
                || \time() - $this->posted < $this->c->user->g_deledit_interval
                || (
                    $this->user->id === $this->editor_id
                    && \time() - $this->edited < $this->c->user->g_deledit_interval
                )
            );
    }

    /**
     * Ссылка на страницу редактирования
     */
    protected function getlinkEdit(): string
    {
        return $this->c->Router->link(
            'EditPost',
            [
                'id' => $this->id,
            ]
        );
    }

    /**
     * Ссылка на страницу редактирования автора и даты
     */
    protected function getlinkAnD(): string
    {
        return $this->c->Router->link(
            'ChangeAnD',
            [
                'id' => $this->id,
            ]
        );
    }

    /**
     * Статус возможности ответа с цитированием
     */
    protected function getcanQuote(): bool
    {
        return $this->parent->canReply;
    }

    /**
     * Ссылка на страницу ответа с цитированием
     */
    protected function getlinkQuote(): string
    {
        return $this->c->Router->link(
            'NewReply',
            [
                'id'    => $this->parent->id,
                'quote' => $this->id,
            ]
        );
    }

    /**
     * Ссылка на страницу данных об ip
     */
    protected function getlinkGetHost(): string
    {
        return $this->c->Router->link(
            'AdminHost',
            [
                'ip' => $this->poster_ip,
            ]
        );
    }

    /**
     * Ссылка на установку/сброс статуса 'Решение'
     */
    protected function getlinkSolution(): string
    {
        return $this->c->Router->link(
            'ChSolution',
            [
                'id' => $this->id,
            ]
        );
    }

    /**
     * HTML код сообщения
     */
    public function html(): string
    {
        return $this->c->censorship->censor($this->c->Parser->parseMessage($this->message, (bool) $this->hide_smilies));
    }

    /**
     * Проверяет возможность реагировать на этот пост
     */
    protected function getuseReaction(): bool
    {
        return $this->c->userRules->canUseReaction($this);
    }

    /**
     * Возвращает данные по реакции на сообщение
     */
    public function reactionData(bool $allow = true): ?array
    {
        return $this->c->reactions->generateForm($this, $allow);
    }
}
