<?php
/**
 * This file is part of the ForkBB <https://forkbb.org, https://github.com/forkbb>.
 *
 * @copyright (c) Visman <mio.visman@yandex.ru, https://github.com/MioVisman>
 * @license   The MIT License (MIT)
 */

declare(strict_types=1);

namespace ForkBB\Models\Pages;

use ForkBB\Models\Model;
use ForkBB\Models\Draft\Draft;
use ForkBB\Models\Forum\Forum;
use function \ForkBB\{__, size};

trait PostFormTrait
{
    const NUM_COLORS = 68;

    /**
     * Возвращает данные для построения формы создания темы/сообщения
     */
    protected function messageForm(?Model $model, string $marker, array $args, string $config): array
    {
        $vars = $args['_vars'] ?? null;

        unset($args['_vars']);

        $config    = \array_flip(\explode('.', $config));
        $about     = isset($config['about']);
        $quick     = isset($config['quick']);
        $first     = isset($config['first']);
        $last      = isset($config['last']);
        $edit      = isset($config['edit']);
        $pm        = isset($config['pm']);
        $mngrLevel = $this->user->isAdmin ? 100 : (null !== $model ? $this->user->modLevel($model) : 0);
        $preMod    = $this->userRules->forPreModeration($model);
        $autofocus = $quick ? null : true;
        $form      = [
            'action'  => $this->c->Router->link($marker, $args),
            'enctype' => 'multipart/form-data',
            'hidden'  => [
                'token' => $this->c->Csrf->create($marker, $args),
            ],
            'sets'    => [],
            'btns'    => [],
        ];

        if ($preMod) {
            $form['btns']['pre_mod'] = [
                'type'  => 'submit',
                'class' => $this->draft instanceof Draft && 0 === $this->draft->pre_mod ? ['f-opacity'] : null,
                'value' => __('To pre-moderation'),
            ];

        } else {
            $form['btns']['submit'] = [
                'type'  => 'submit',
                'class' => $this->draft instanceof Draft ? ['f-opacity'] : null,
                'value' => __($first && ! $pm && ! $edit ? 'Create topic' : 'Submit'),
            ];
        }

        $form['btns']['preview'] = [
            'type'  => 'submit',
            'value' => __('Preview'),
            'class' => ['f-opacity'],
        ];

        if (
            ! $quick
            && ! $about
        ) {
            $form['btns']['cancel'] = [
                'type'  => 'btn',
                'value' => __('Go back'), // 'Cancel'
                'class' => ['f-opacity', 'f-go-back'],
                'href'  => null === $model ? '' : $model->link,
            ];
        }

        if (
            ! $pm
            && ! $edit
            && ! $about
            && $this->userRules->useDraft
        ) {
            $form['btns']['draft'] = [
                'type'  => 'submit',
                'class' => $this->draft instanceof Draft && 0 === $this->draft->pre_mod  ? null : ['f-opacity'],
                'value' => __('To draft'),
            ];
        }

        $fieldset = [];

        if ($this->user->isGuest) {
            $fieldset['username'] = [
                'class'     => ['w1'],
                'type'      => 'text',
                'minlength' => $this->c->USERNAME['min'],
                'maxlength' => $this->c->USERNAME['max'],
                'caption'   => 'Username',
                'required'  => true,
                'pattern'   => $this->c->USERNAME['jsPattern'],
                'value'     => $vars['username'] ?? null,
                'autofocus' => $autofocus,
            ];
            $autofocus = null;

            if (1 !== $this->config->b_hide_guest_email_fld) {
                $fieldset['email'] = [
                    'class'          => 1 === $this->config->b_force_guest_email ? ['w2'] : ['w2', 'optional'],
                    'type'           => 'text',
                    'maxlength'      => (string) $this->c->MAX_EMAIL_LENGTH,
                    'caption'        => 'Email',
                    'required'       => 1 === $this->config->b_force_guest_email,
                    'pattern'        => '^.*[^@]@[^@].*$',
                    'value'          => $vars['email'] ?? null,
                    'autocapitalize' => 'off',
                ];
            }
        }

        if ($first) {
            $fieldset['subject'] = [
                'class'     => ['w0'],
                'type'      => 'text',
                'maxlength' => $this->c->MAX_SUBJ_LENGTH,
                'caption'   => 'Subject',
                'required'  => true,
                'value'     => $vars['subject'] ?? null,
                'autofocus' => $autofocus,
            ];
            $autofocus = null;

            if (
                1 === $this->config->b_topic_hashtags
                && ! $pm
            ) {
                $fieldset['hashtags'] = [
                    'class'     => ['w0'],
                    'type'      => 'text',
                    'maxlength' => 255,
                    'caption'   => 'Hashtags',
                    'value'     => $vars['hashtags'] ?? null,
                ];
            }

            if (
                1 === $this->config->b_colored_subjects
                && $mngrLevel > 1
                && ! $pm
            ) {
                $colors = [0 => __('No')];

                for ($i = 1; $i <= self::NUM_COLORS; $i++) {
                    $colors[$i] = "▣·{$i}·▣";
                }

                $fieldset['subject_color'] = [
                    'type'    => 'radio',
                    'cprefix' => 'f-color',
                    'values'  => $colors,
                    'value'   => $vars['subject_color'] ?? null,
                    'caption' => 'Topic title color label',
                ];
            }
        }

        $fieldset['message'] = [
            'class'     => ['w0'],
            'type'      => 'textarea',
            'caption'   => 'Message',
            'required'  => ! $about,
            'value'     => $vars['message'] ?? null,
            'autofocus' => $autofocus,
            'maxlength' => $this->c->MAX_POST_SIZE,
        ];

        if (
            $this->user->isGuest
            || empty($this->user->last_post)
        ) {
            if (1 === $this->config->b_ant_hidden_ch) {
                $fieldset['terms'] = [
                    'class'   => ['w0'],
                    'type'    => 'checkbox',
                    'label'   => 'I agree to the Terms of Use',
                    'checked' => false,
                ];
            }

            if (1 === $this->config->b_ant_use_js) {
                $form['hidden']['nekot'] = '';
            }
        }

        $form['sets']['uesm'] = [
            'fields' => $fieldset,
        ];

        if ($this->userRules->useUpload) {
            $limit          = $this->user->g_up_size_kb * 1024;
            $form['maxfsz'] = $limit;

            $form['sets']['uesm-attachments'] = [
                'legend' => 'Attachments',
                'fields' => [
                    'attachments[]' => [
                        'type'     => 'file',
                        'help'     => ['%1$s (%2$s max size)', \strtr($this->user->g_up_ext, [',' => ', ']), size($limit)],
                        'accept'   => '.' . \strtr($this->user->g_up_ext, [',' => ',.']),
                        'multiple' => true,
                        'data'     => [
                            'd' => $this->c->Router->link('Admix', ['action' => 'upload']),
                        ],
                    ]
                ],
            ];
        }

        $autofocus = null;
        $fieldset  = [];

        if (! $pm) {
            if ($mngrLevel > 0) {
                if ($first) {
                    if ($mngrLevel > 1) {
                        $fieldset['stick_topic'] = [
                            'type'    => 'checkbox',
                            'label'   => 'Stick topic',
                            'checked' => (bool) ($vars['stick_topic'] ?? false),
                        ];
                    }

                    $fieldset['stick_fp'] = [
                        'type'    => 'checkbox',
                        'label'   => 'Stick first post',
                        'checked' => (bool) ($vars['stick_fp'] ?? false),
                    ];
                }

                if (
                    $edit
                    && ! $about
                    && ! $model->user->isGuest
                    && ! $model->user->isAdmin
                ) {
                    $fieldset['edit_post'] = [
                        'type'    => 'checkbox',
                        'label'   => 'EditPost edit',
                        'checked' => (bool) ($vars['edit_post'] ?? false),
                    ];
                }
            }

            if (
                ! $edit
                && ! $about
            ) {
                if (
                    ! $first
                    && ! $this->user->isGuest
                    && (
                        $mngrLevel > 0
                        || $model->last_post + $this->user->g_force_merge_interval < \time()
                    )
                ) {
                    $fieldset['merge_post'] = [
                        'type'    => 'checkbox',
                        'label'   => 'Merge posts',
                        'checked' => (bool) ($vars['merge_post'] ?? true),
                    ];
                }

                if (
                    ! $preMod
                    && 1 === $this->config->b_topic_subscriptions
                    && true === $this->user->subscrPossible
                ) {
                    $subscribed = ! $first && $model->is_subscribed;

                    if ($quick) {
                        if (
                            $subscribed
                            || $this->user->auto_notify
                        ) {
                            $form['hidden']['subscribe'] = '1';
                        }

                    } else {
                        $fieldset['subscribe'] = [
                            'type'    => 'checkbox',
                            'label'   => $subscribed ? 'Stay subscribed' : 'New subscribe',
                            'checked' => (bool) ($vars['subscribe'] ?? ($subscribed || $this->user->auto_notify)),
                        ];
                    }
                }
            }
        }

        if (
            ! $quick
            && 1 === $this->config->b_smilies
        ) {
            $fieldset['hide_smilies'] = [
                'type'    => 'checkbox',
                'label'   => 'Hide smilies',
                'checked' => (bool) ($vars['hide_smilies'] ?? false),
            ];
        }

        if (
            $mngrLevel > 0
            && $last
            && $edit
            && ! $pm
            && ! $about
        ) {
            $fieldset['not_calc'] = [
                'type'    => 'checkbox',
                'label'   => 'Not calc topic',
                'checked' => (bool) ($vars['not_calc'] ?? false),
            ];
        }

        if (
            $mngrLevel > 1
            && 1 === $this->config->b_premoderation
            && ! $preMod
            && ! $pm
            && $first
        ) {
            $fieldset['premoderation'] = [
                'type'    => 'radio',
                'values'  => [
                    -1 => __('No '),
                    0  => __('Default '),
                    1  => __('Yes '),
                ],
                'value'   => $vars['premoderation'] ?? 0,
                'caption' => 'Pre-moderation replies',
            ];
        }

        if (
            $this->user->isAdmin
            && $first
            && $edit
            && ! $pm
            && ! $about
            && ! $model->user->isGuest
        ) {
            $this->c->Lang->load('admin_forums');

            $fieldset['ts_rules'] = [
                'type'    => 'select',
                'options' => [
                    0 => __('TS rules option 0'),
                    1 => __('TS rules option 1'),
                    2 => __('TS rules option 2'),
                    3 => __('TS rules option 3'),
                    6 => __('TS rules option 6'),
                    7 => __('TS rules option 7'),
                    8 => __('TS rules option 8'),
                ],
                'value'   => $vars['ts_rules'] ?? 0,
                'caption' => 'TS rules label',
            ];
        }

        if ($fieldset) {
            $type                         = \count($fieldset) > 3 ? 'summary' : 'legend';
            $form['sets']['uesm-options'] = [
                $type    => 'Options',
                'fields' => $fieldset,
            ];
        }

        if (
            $first
            && ! $pm
            && $this->userRules->usePoll
        ) {
            $form['sets']['uesm-poll-details'] = [
                'details' => 'Poll legend',
                'start'   => true,
            ];

            $term = $edit && $model->parent->poll_term
                ? $model->parent->poll_term
                : $this->config->i_poll_term;

            $fieldset = [];

            $fieldset['poll_enable'] = [
                'type'     => 'checkbox',
                'label'    => 'Include poll',
                'checked'  => (bool) ($vars['poll_enable'] ?? false),
                'disabled' => $vars['pollNoEdit'] ?? null,
            ];
            $fieldset["poll[duration]"] = [
                'type'     => 'number',
                'min'      => '0',
                'max'      => '366',
                'value'    => $vars['poll']['duration'] ?? 0,
                'caption'  => 'Poll duration label',
                'help'     => 'Poll duration help',
                'disabled' => $vars['pollNoEdit'] ?? null,
            ];
            $fieldset['poll[hide_result]'] = [
                'type'     => 'checkbox',
                'label'    => ['Hide poll results up to %s voters', $term],
                'checked'  => (bool) ($vars['poll']['hide_result'] ?? false),
                'disabled' => $vars['pollNoEdit'] ?? null,
            ];

            $form['sets']['uesm-poll'] = [
                'fields' => $fieldset,
            ];

            for ($qid = 1; $qid <= $this->config->i_poll_max_questions; $qid++) {
                $fieldset = [];

                $fieldset["poll[question][{$qid}]"] = [
                    'type'      => 'text',
                    'maxlength' => '240',
                    'caption'   => 'Question text label',
                    'value'     => $vars['poll']['question'][$qid] ?? null,
                    'disabled'  => $vars['pollNoEdit'] ?? null,
                ];
                $fieldset["poll[type][{$qid}]"] = [
                    'type'     => 'number',
                    'min'      => '1',
                    'max'      => (string) $this->config->i_poll_max_fields,
                    'value'    => $vars['poll']['type'][$qid] ?? 1,
                    'caption'  => 'Answer type label',
                    'help'     => 'Answer type help',
                    'disabled' => $vars['pollNoEdit'] ?? null,
                ];

                for ($fid = 1; $fid <= $this->config->i_poll_max_fields; $fid++) {
                    $fieldset["poll[answer][{$qid}][{$fid}]"] = [
                        'type'      => 'text',
                        'maxlength' => '240',
                        'caption'   => ['Answer %s label', $fid],
                        'value'     => $vars['poll']['answer'][$qid][$fid] ?? null,
                        'disabled'  => $vars['pollNoEdit'] ?? null,
                    ];
                }

                $form['sets']["uesm-q-{$qid}"] = [
                    'legend' => ['Question %s legend', $qid],
                    'fields' => $fieldset,
                ];
            }

            $form['sets']['uesm-poll-details-end'] = [
                'details' => true,
                'start'   => false,
            ];

            $this->pageHeader('pollJS', 'script', 9000, [
                'src' => $this->publicLink('/js/poll.js'),
            ]);
        }

        if (1 === $this->config->b_message_bbcode) {
            $form = $this->setSCEditor($form, 'message');
        }

        return $form;
    }

    protected function setSCEditor(array $form, string $field)
    {
        foreach ($form['sets'] as &$section) {
            if (empty($section['fields'])) {
                continue;
            }

            foreach ($section['fields'] as $key => &$cur) {
                if (
                    $key === $field
                    && isset($cur['type'])
                    && 'textarea' === $cur['type']
                ) {
                    $smilies = $hidden = [];
                    $smiliesEnabled    = '0';

                    if (1 === $this->config->b_smilies) {
                        $smiliesEnabled = '1';

                        foreach ($this->c->smilies->list as $sm) {
                            if (isset($smilies[$sm['sm_image']])) {
                                $hidden[$sm['sm_code']] = $sm['sm_image'];

                            } else {
                                $smilies[$sm['sm_image']] = $sm['sm_code'];
                            }
                        }
                    }

                    $scConfig = \json_encode([
                        'style'         => $this->publicLink("/style/{$this->user->style}/sccontent.css", true)
                                            ?: $this->publicLink('/style/other/sc/content/default.css'),
                        'locale'        => __('lang_identifier'),
                        'emoticonsRoot' => $this->c->PUBLIC_URL . '/img/sm/',
                        'emoticons'     => [
                            'dropdown' => \array_flip($smilies),
                            'hidden'   => $hidden,
                        ],
                        'plugins' => 'alternative-lists,undo,emojis',
                    ]);
                    $cur['data'] = [
                        'SCEditorConfig' => $scConfig,
                        'smiliesEnabled' => $smiliesEnabled,
                        'linkEnabled'    => $this->user->g_post_links,
                        'blackList'      => \implode('|', $this->config->a_bb_black_mes), // ???? a_bb_black_sig
                        'whiteList'      => \implode('|', $this->config->a_bb_white_mes), // ???? a_bb_white_sig'
                    ];

                    $this->pageHeader('sceditor', 'script', 9600, [
                        'src' => $this->publicLink('/js/sc/sceditor.js'),
                    ]);
                    $this->pageHeader('scmonocons', 'script', 9550, [
                        'src' => $this->publicLink('/js/sc/icons/monocons.js'),
                    ]);
                    $this->pageHeader('scbbcode', 'script', 9550, [
                        'src' => $this->publicLink('/js/sc/formats/bbcode.js'),
                    ]);
                    $this->pageHeader('scalternative-lists', 'script', 9550, [
                        'src' => $this->publicLink('/js/sc/plugins/alternative-lists.js'),
                    ]);
                    $this->pageHeader('scundo', 'script', 9550, [
                        'src' => $this->publicLink('/js/sc/plugins/undo.js'),
                    ]);
                    $this->pageHeader('scundo', 'script', 9550, [
                        'src' => $this->publicLink('/js/sc/plugins/emojis.js'),
                    ]);
                    $this->pageHeader('sclanguage', 'script', 9550, [
                        'src' => $this->publicLink('/js/sc/languages/' . __('lang_identifier') . '.js'),
                    ]);
                    $this->pageHeader('scloader', 'script', 9500, [
                        'src' => $this->publicLink('/js/scloader.js'),
                    ]);
                    $this->pageHeader('scdefaultstyle', 'link', 9500, [
                        'rel'  => 'stylesheet',
                        'type' => 'text/css',
                        'href' => $this->publicLink("/style/other/sc/default.css"),
                    ]);

                    if ($this->user->g_post_links) {
                        $this->pageHeader('imgbb', 'script', 0, [
                            'src' => $this->publicLink('/js/imgbb.js'),
                        ]);
                        $this->pageHeader('postimages', 'script', 0, [
                            'src' => $this->publicLink('/js/postimages.js'),
                        ]);
                    }

                    unset($cur);

                    $this->addRulesToCSP(['style-src' => '\'unsafe-inline\'']);

                    break 2;
                }
            }
        }

        return $form;
    }
}
