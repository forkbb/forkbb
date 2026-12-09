<?php
/**
 * This file is part of the ForkBB <https://forkbb.org, https://github.com/forkbb>.
 *
 * @copyright (c) Visman <mio.visman@yandex.ru, https://github.com/MioVisman>
 * @license   The MIT License (MIT)
 */

declare(strict_types=1);

namespace ForkBB\Models\Subscription;

use ForkBB\Models\Method;
use ForkBB\Models\Forum\Forum;
use ForkBB\Models\Post\Post;
use ForkBB\Models\Topic\Topic;
use function \ForkBB\__;

class Send extends Method
{
    /**
     * Рассылает письма по подпискам для новых тем/ответов
     * Через $topic иожет быть передано время публикации пред. сообщения
     */
    public function send(Post $post, null|int|Topic $topic = null): void
    {
        if ($topic instanceof Topic) {
            $newTopic     = true;
            $tplNameFull  = 'new_topic_full.tpl';
            $tplNameShort = 'new_topic.tpl';
            $forum        = $topic->parent;

            $vars = [
                ':uid'  => $this->c->user->id,
                ':fid'  => $forum->id,
                ':prev' => \time() - 1209600, // 60 * 60 * 24 * 14
            ];
            $query = 'SELECT u.id, u.username, u.group_id, u.email, u.email_confirmed, u.notify_with_post, u.language, u.ntfy_subscr, u.telegram_chat_id
                FROM ::users AS u
                INNER JOIN ::forum_subscriptions AS s ON u.id=s.user_id
                LEFT JOIN ::online AS o ON u.id=o.user_id
                WHERE s.forum_id=?i:fid AND u.id!=?i:uid AND COALESCE(o.logged, u.last_visit)>?i:prev';

        } else {
            $prev         = \is_int($topic) ? $topic : null;
            $newTopic     = false;
            $tplNameFull  = 'new_reply_full.tpl';
            $tplNameShort = 'new_reply.tpl';
            $topic        = $post->parent;
            $forum        = $topic->parent;

            $vars = [
                ':uid'  => $this->c->user->id,
                ':tid'  => $topic->id,
                ':prev' => $prev ?? $this->c->posts->previousPost($post, false),
            ];
            $query = 'SELECT u.id, u.username, u.group_id, u.email, u.email_confirmed, u.notify_with_post, u.language, u.ntfy_subscr, u.telegram_chat_id
                FROM ::users AS u
                INNER JOIN ::topic_subscriptions AS s ON u.id=s.user_id
                LEFT JOIN ::online AS o ON u.id=o.user_id
                WHERE s.topic_id=?i:tid AND u.id!=?i:uid AND COALESCE(o.logged, u.last_visit)>?i:prev';
        }

        $data   = [];
        $grPerm = [
            $this->c->user->group_id => true,
        ];
        $nUsers = [];

        $stmt = $this->c->DB->query($query, $vars);

        while ($row = $stmt->fetch()) {
            $user = $this->c->users->create($row);

            if (
                false === $user->subscrPossible
                || $this->c->bans->banFromName($user->username) > 0
                || $this->c->Online->isOnline($user)
            ) {
                continue;
            }

            $grPerm[$user->group_id] ??= $this->c->ForumManager->init($user->group_id)->get($forum->id) instanceof Forum;

            if (! $grPerm[$user->group_id]) {
                continue;

            } elseif (true === $user->subscrPossibleTele) {
                $nUsers[] = $user;

                continue;

            } elseif (1 !== $user->email_confirmed) {
                continue;
            }

            if (empty($data[$user->language])) {
                $data[$user->language] = [
                    'short' => [],
                    'full'  => [],
                ];
            }

            $type                                       = 1 === $user->notify_with_post ? 'full' : 'short';
            $data[$user->language][$type][$user->email] = $user->username;
        }

        if (! empty($nUsers)) {
            $this->c->notifications->notifyAboutSubscription($post, $newTopic, $nUsers);
        }

        foreach ($data as $lang => $dataLang) {
            $this->c->Lang->load('common', $lang);

            if ($newTopic) {
                $tplData = [
                    'forumName'       => $forum->name,
                    'poster'          => $topic->poster,
                    'topicSubject'    => $topic->name,
                    'topicLink'       => $topic->link,
                    'unsubscribeLink' => $forum->link,
                    'button'          => __('Unsubscribe'),
                    'fMailer'         => $this->c->config->o_board_title,
                ];

            } else {
                $tplData = [
                    'forumName'       => $forum->name,
                    'replier'         => $post->poster,
                    'topicSubject'    => $topic->name,
                    'postLink'        => $post->link,
                    'unsubscribeLink' => $topic->link,
                    'button'          => __('Unsubscribe'),
                    'fMailer'         => $this->c->config->o_board_title,
                ];
            }

            if (! empty($dataLang['short'])) {
                $this->c->Mail
                    ->reset()
                    ->setFolder($this->c->DIR_LANG)
                    ->setLanguage($lang)
                    ->setTpl($tplNameShort, $tplData);

                foreach ($dataLang['short'] as $email => $name) {
                    $this->c->Mail->addTo($email, $name);
                }

                $sent   = $this->c->Mail->send();
                $errors = $this->c->Mail->getErrors();

                if (! $sent) {
                    $this->c->Log->error('Subscription, short: Email(s) not sent', [
                        'to'      => $this->c->Mail->getTo(),
                        'errors'  => $errors,
                        'logs'    => $this->c->Mail->getLogs(true),
                        'headers' => false,
                    ]);

                } elseif (! empty($errors)) {
                    $this->c->Log->warning('Subscription, short: Email(s) sent, but there are errors', [
                        'errors'  => $errors,
                        'logs'    => $this->c->Mail->getLogs(true),
                        'headers' => false,
                    ]);
                }
            }

            if (! empty($dataLang['full'])) {
                // $message = $this->c->Parser->prepare($post->message); // парсер хранит сообщение
                $tplData['message'] = $this->c->Parser->parseMessage(null, (bool) $post->hide_smilies);

                $this->c->Mail
                    ->reset()
                    ->setFolder($this->c->DIR_LANG)
                    ->setLanguage($lang)
                    ->setTpl($tplNameFull, $tplData);

                foreach ($dataLang['full'] as $email => $name) {
                    $this->c->Mail->addTo($email, $name);
                }

                $sent   = $this->c->Mail->send();
                $errors = $this->c->Mail->getErrors();

                if (! $sent) {
                    $this->c->Log->error('Subscription, full: Email(s) not sent', [
                        'to'      => $this->c->Mail->getTo(),
                        'errors'  => $errors,
                        'logs'    => $this->c->Mail->getLogs(true),
                        'headers' => false,
                    ]);

                } elseif (! empty($errors)) {
                    $this->c->Log->warning('Subscription, full: Email(s) sent, but there are errors', [
                        'errors'  => $errors,
                        'logs'    => $this->c->Mail->getLogs(true),
                        'headers' => false,
                    ]);
                }
            }
        }

        $this->c->Lang->load('common', $this->c->user->language);
    }
}
