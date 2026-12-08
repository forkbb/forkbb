<?php
/**
 * This file is part of the ForkBB <https://forkbb.org, https://github.com/forkbb>.
 *
 * @copyright (c) Visman <mio.visman@yandex.ru, https://github.com/MioVisman>
 * @license   The MIT License (MIT)
 */

declare(strict_types=1);

namespace ForkBB\Models\Pages\Admin;

use ForkBB\Core\Validator;
use ForkBB\Models\Page;
use ForkBB\Models\Pages\Admin;
use function \ForkBB\__;

class MailSenders extends Admin
{
    /**
     * Общая форма отправителей электронной почты и её обработка
     */
    public function senders(array $args, string $method): Page
    {
        $this->c->Lang->load('validator');
        $this->c->Lang->load('admin_mail_senders');

        if ('POST' === $method) {
            $v = $this->c->Validator->reset()
                ->addRules([
                    'token'        => 'token:AdminMailSenders',
                    'form.*.pos'   => 'required|integer|min:1|max:2147483647',
                    'form.*.allow' => 'checkbox',
                ])->addAliases([
                ])->addArguments([
                ])->addMessages([
                ]);

            if ($v->validation($_POST)) {
                $senders = $this->config->a_email_senders;
                $form    = $v->form;

                foreach ($senders as $sender => &$set) {
                    $set['pos'] = $form[$sender]['pos'] ?? \PHP_INT_MAX;
                    $set['use'] = ! empty($form[$sender]['allow']);
                }

                unset($set);

                \uasort($senders, function ($a, $b) {
                    return $a['pos'] <=> $b['pos'];
                });

                foreach ($senders as $sender => &$set) {
                    unset($set['pos']);
                }

                unset($set);

                $this->config->a_email_senders = $senders;

                $this->config->save();

                return $this->c->Redirect->page('AdminMailSenders')->message('Mail senders updated redirect', FORK_MESS_SUCC);
            }

            $this->fIswev  = $v->getErrors();
        }

        $this->nameTpl   = 'admin/form';
        $this->aIndex    = 'options';
        $this->aCrumbs[] = [$this->c->Router->link('AdminMailSenders'), 'Mail Senders'];
        $this->form      = $this->formView();
        $this->classForm = ['mail-senders', 'inline'];
        $this->titleForm = 'Mail Senders';

        return $this;
    }

    /**
     * Подготавливает массив данных для формы
     */
    protected function formView(): array
    {
        $form = [
            'action' => $this->c->Router->link('AdminMailSenders'),
            'hidden' => [
                'token' => $this->c->Csrf->create('AdminMailSenders'),
            ],
            'sets'   => [],
            'btns'   => [
                'new' => [
                    'type'  => 'btn',
                    'class' => 'f-fbtn-new',
                    'value' => __('Add'),
                    'href'  => $this->c->Router->link('AdminMailSender', ['sender' => 'new']),
                ],
                'save' => [
                    'type'  => 'submit',
                    'value' => __('Save changes'),
                ],
            ],
        ];

        $pos = 1;

        foreach ($this->config->a_email_senders as $sender => $set) {
            $fields = [];
            $fields["name-{$pos}"] = [
                'class'   => ['name', 'provider'],
                'type'    => 'btn',
                'value'   => $sender . ' [ ' . (empty($set['host']) ? 'PHP' : 'SMTP') . ' ]',
                'caption' => 'Sender label',
                'href'    => $this->c->Router->link('AdminMailSender', ['sender' => $sender]),
            ];
            $fields["form[{$sender}][pos]"] = [
                'class'   => ['position', 'provider'],
                'type'    => 'number',
                'min'     => '1',
                'max'     => '2147483647',
                'value'   => $pos,
                'caption' => 'Position label',
            ];
            $fields["form[{$sender}][allow]"] = [
                'class'   => ['allow', 'provider'],
                'type'    => 'checkbox',
                'checked' => $set['use'],
                'caption' => 'Allow label',
            ];
            $form['sets']["mail-sender-{$pos}"] = [
                'class'  => ['provider', 'inline'],
                'legend' => $sender,
                'fields' => $fields,
            ];

            ++$pos;
        }

        return $form;
    }

    /**
     * Дополнительная обработка строки фильтра
     */
    public function vCheckFilter(Validator $v, string $filter): string
    {
        if (isset($filter[0])) {
            $cnds = \array_filter(
                \array_map('\\trim',
                    \explode(',',
                        \ltrim($filter, '!')
                    )
                )
            );

            if (empty($cnds)) {
                return '';
            }

            $filter = '!' === $filter[0] ? '!' : '';

            foreach ($cnds as $cnd) {
                $p1 = \strpos($cnd, '@');
                $p2 = \strpos($cnd, '.');

                if (
                    false !== $p1
                    || 0 === $p2
                ) {
                    $filter .= $cnd;

                } elseif ('localhost' === $cnd) {
                    $filter .= '@' . $cnd;

                } else {
                    $filter .= '.' . $cnd;
                }

                $filter .= ',';
            }

        }

        return \rtrim($filter, ',');
    }

    /**
     * Форма выбранного отправителя электронной почты и её обработка
     */
    public function sender(array $args, string $method): Page
    {
        if ('new' === $args['sender']) {
            $new  = true;
            $set  = [];
            $name = 'New sender';

        } else {
            $new = false;
            $set = $this->config->a_email_senders[$args['sender']] ?? null;

            if (null === $set) {
                return $this->c->Message->message('Bad request');
            }

            $name = $args['sender'];
        }

        $this->c->Lang->load('validator');
        $this->c->Lang->load('admin_mail_senders');

        $senders = $this->config->a_email_senders;

        if ('POST' === $method) {
            $v = $this->c->Validator->reset()
                ->addValidators([
                    'check_filter'    => [$this, 'vCheckFilter'],
                ])->addRules([
                    'token'          => 'token:AdminMailSender',
                    'sender'         => $new ? 'required|string:trim|email|not_in:' . \implode(',', \array_keys($senders)) : 'absent', // ???? , & | в адресах?
                    'host'           => 'exist|string:trim|max:255',
                    'protocol'       => 'required|string|in:no,ssl,tls',
                    'user'           => 'exist|string:trim|max:255',
                    'pass'           => 'exist|string:trim|max:255',
                    'changeSmtpPass' => 'checkbox',
                    'filter'         => 'exist|string:trim|check_filter|max:255',
                    'add'            => $new ? 'string' : 'absent',
                    'save'           => $new ? 'absent' : 'string',
                    'delete'         => $new ? 'absent' : 'string',
                    'confirmDel'     => $new ? 'absent' : 'checkbox',
                ])->addAliases([
                    'sender'         => 'Webmaster e-mail label',
                    'host'           => 'SMTP address label',
                    'protocol'       => 'Security protocol label',
                    'user'           => 'SMTP username label',
                    'pass'           => 'SMTP password label',
                    'filter'         => 'Email filter label',
                ])->addArguments([
                    'token' => $args,
                ])->addMessages([
                ]);

            if ($v->validation($_POST)) {
                $page   = null;
                $status = FORK_MESS_SUCC;

                if (! empty($v->delete)) {
                    $page = 'AdminMailSenders';
                    $args = [];

                    if (empty($v->confirmDel)) {
                        $message = 'No confirm redirect';
                        $status  = FORK_MESS_WARN;

                    } else {
                        $message = 'Sender deleted redirect';

                        unset($senders[$name]);
                    }

                } elseif (
                    $new
                    && ! empty($v->add)
                ) {
                    $senders[$v->sender] = [
                        'host'     => $v->host,
                        'user'     => $v->user,
                        'pass'     => $v->pass,
                        'protocol' => $v->protocol,
                        'filter'   => $v->filter,
                        'use'      => false,
                    ];

                    $page    = 'AdminMailSender';
                    $args    = ['sender' => $v->sender];
                    $message = 'Sender added redirect';

                } elseif (
                    ! $new
                    && ! empty($v->save)
                ) {
                    $set['host']     = $v->host;
                    $set['user']     = $v->user;
                    $set['protocol'] = $v->protocol;
                    $set['filter']   = $v->filter;

                    if ($v->changeSmtpPass) {
                        $set['pass'] = $v->pass;
                    }

                    $senders[$name] = $set;

                    $page    = 'AdminMailSender';
                    $message = 'Sender updated redirect';
                }

                if (null !== $page) {
                    $this->config->a_email_senders = $senders;

                    $this->config->save();

                    return $this->c->Redirect->page($page, $args)->message($message, $status);
                }
            }

            $set           = $v->getData();
            $this->fIswev  = $v->getErrors();
        }

        $this->nameTpl   = 'admin/form';
        $this->aIndex    = 'options';
        $this->aCrumbs[] = [$this->c->Router->link('AdminMailSender', ['sender' => $args['sender']]), $name];
        $this->aCrumbs[] = [$this->c->Router->link('AdminMailSenders'), 'Mail Senders'];
        $this->form      = $this->formEdit($args['sender'], $set, $new);
        $this->classForm = ['mail-sender'];
        $this->titleForm = $name;

        return $this;
    }

    /**
     * Подготавливает массив данных для формы
     */
    protected function formEdit(string $sender, array $set, bool $new): array
    {
        $form = [
            'action' => $this->c->Router->link('AdminMailSender', ['sender' => $sender]),
            'hidden' => [
                'token' => $this->c->Csrf->create('AdminMailSender', ['sender' => $sender]),
            ],
            'sets'   => [
                'sender' => [
                    'fields' => [
                        'sender' => [
                            'type'           => $new ? 'text' : 'str',
                            'maxlength'      => (string) $this->c->MAX_EMAIL_LENGTH,
                            'value'          => $set['sender'] ?? $sender,
                            'caption'        => 'Webmaster e-mail label',
                            'help'           => 'Webmaster e-mail help',
                            'required'       => true,
                            'pattern'        => '.+@.+',
                            'autocapitalize' => 'off',
                        ],
                        'host' => [
                            'type'      => 'text',
                            'maxlength' => '255',
                            'value'     => $set['host'] ?? '',
                            'caption'   => 'SMTP address label',
                            'help'      => 'SMTP address help',
                        ],
                        'protocol' => [
                            'type'    => 'radio',
                            'value'   => $set['protocol'] ?? 'no',
                            'values'  => ['no' => __('No'), 'ssl' => 'SSL', 'tls' => 'TLS'],
                            'caption' => 'Security protocol label',
                            'help'    => 'Security protocol help',
                        ],
                        'user' => [
                            'type'      => 'text',
                            'maxlength' => '255',
                            'value'     => $set['user'] ?? '',
                            'caption'   => 'SMTP username label',
                            'help'      => 'SMTP username help',
                        ],
                        'pass' => [
                            'type'      => 'password',
                            'maxlength' => '255',
                            'value'     => empty($set['pass']) ? '' : '********',
                            'caption'   => 'SMTP password label',
                            'help'      => 'SMTP password help',
                        ],
                        'changeSmtpPass' => [
                            'type'    => 'checkbox',
                            'caption' => '',
                            'label'   => 'SMTP change password help',
                        ],
                        'filter' => [
                            'type'      => 'text',
                            'maxlength' => '255',
                            'value'     => $set['filter'] ?? '',
                            'caption'   => 'Email filter label',
                            'help'      => 'Email filter help',
                        ],

                    ],
                ]
            ],
        ];

        if ($new) {
            $form['btns'] = [
                'add' => [
                    'type'  => 'submit',
                    'value' => __('Add'),
                ],
            ];

        } else {
            $form['sets']['confirm'] = [
                'fields' => [
                    'confirmDel' => [
                        'type'    => 'checkbox',
                        'caption' => '',
                        'label'   => 'Confirm delete help',
                    ],
                ],
            ];
            $form['btns'] = [
                'save' => [
                    'type'  => 'submit',
                    'value' => __('Save changes'),
                ],
                'delete' => [
                    'type'  => 'submit',
                    'class' => 'f-fbtn-delete',
                    'value' => __('Delete'),
                ],
            ];
        }

        return $form;
    }
}
