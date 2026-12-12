<?php
/**
 * This file is part of the ForkBB <https://forkbb.org, https://github.com/forkbb>.
 *
 * @copyright (c) Visman <mio.visman@yandex.ru, https://github.com/MioVisman>
 * @license   The MIT License (MIT)
 */

declare(strict_types=1);

namespace ForkBB\Models\Pages\Profile;

use ForkBB\Models\Page;
use ForkBB\Models\Pages\Profile;
use function \ForkBB\__;

class Pass extends Profile
{
    /**
     * Подготавливает данные для шаблона смены пароля
     */
    public function pass(array $args, string $method): Page
    {
        if (
            false === $this->initProfile($args['id'])
            || ! $this->rules->editPass
        ) {
            return $this->c->Message->message('Bad request');
        }

        $this->c->Lang->load('validator');

        if ('POST' === $method) {
            $v = $this->c->Validator->reset()
                ->addValidators([
                    'check_password' => [$this, 'vCheckPassword'],
                ])->addRules([
                    'token'     => 'token:EditUserPass',
                    'password'  => 'required|string|max:10000|check_password',
                    'new_pass'  => 'required|string|max:10000|password',
                    'change'    => 'required|string',
                ])->addAliases([
                    'new_pass'  => 'New passphrase',
                    'password'  => 'Your passphrase',
                ])->addArguments([
                    'token'     => $args,
                ])->addMessages([
                ]);

            if ($v->validation($_POST)) {
                $this->curUser->password = \password_hash($v->new_pass, $this->c->PASSHASH['algo'], $this->c->PASSHASH['options']);

                $this->c->users->update($this->curUser);

                if ($this->rules->my) {
                    $this->c->Cookie->deleteUser();
                    $this->c->Online->delete($this->curUser, true);
                    $this->c->users->updateLastVisit($this->curUser);

                    return $this->c->Redirect->page('Login')->message('Passphrases updated', FORK_MESS_SUCC, 5); // ???? нужна передача данных между скриптами не привязанная к пользователю

                } else {
                    return $this->c->Redirect->page('EditUserProfile', $args)->message('Passphrases updated redirect', FORK_MESS_SUCC);
                }
            }

            $this->fIswev = $v->getErrors();
        }

        $this->identifier      = ['profile', 'profile-pass'];
        $this->crumbs          = $this->crumbs(
            [
                $this->c->Router->link('EditUserPass', $args),
                'Change passphrase title',
            ],
            [
                $this->c->Router->link('EditUserProfile', $args),
                'Editing profile',
            ]
        );
        $this->form            = $this->form($args);
        $this->actionBtns      = $this->btns('edit');
        $this->profileIdSuffix = '-pass';

        return $this;
    }

    /**
     * Создает массив данных для формы
     */
    protected function form(array $args): array
    {
        $form = [
            'action' => $this->c->Router->link('EditUserPass', $args),
            'hidden' => [
                'token' => $this->c->Csrf->create('EditUserPass', $args),
            ],
            'sets'   => [
                'new-pass' => [
                    'class'  => ['data-edit'],
                    'fields' => [
                        'new_pass' => [
                            'autofocus' => true,
                            'type'      => 'password',
                            'caption'   => 'New passphrase',
                            'required'  => true,
                            'minlength' => $this->c->PASSPHRASE['min'],
                            'help'      => 'Passphrase help',
                        ],
                        'password' => [
                            'type'      => 'password',
                            'caption'   => 'Your passphrase',
                            'required'  => true,
                        ],
                    ],
                ],
            ],
            'btns'   => [
                'change' => [
                    'type'  => 'submit',
                    'value' => __('Submit'),
                ],
            ],
        ];

        return $form;
    }
}
