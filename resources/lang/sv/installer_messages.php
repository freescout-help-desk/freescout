<?php

return [

    /*
     *
     * Shared translations.
     *
     */
    'title'  => 'FreeScout-installation',
    'next'   => 'Nästa steg',
    'back'   => 'Föregående',
    'finish' => 'Installera',
    'forms'  => [
        'errorTitle' => 'Följande fel uppstod:',
    ],

    /*
     *
     * Home page translations.
     *
     */
    'welcome' => [
        'templateTitle' => 'Välkommen',
        'title'         => 'FreeScout-installation',
        'message'       => 'Enkel installations- och konfigurationsguide.',
        'next'          => 'Kontrollera krav',
    ],

    /*
     *
     * Requirements page translations.
     *
     */
    'requirements' => [
        'templateTitle' => 'Steg 1 | Serverkrav',
        'title'         => 'Serverkrav',
        'next'          => 'Kontrollera behörigheter',
    ],

    /*
     *
     * Permissions page translations.
     *
     */
    'permissions' => [
        'templateTitle' => 'Steg 2 | Behörigheter',
        'title'         => 'Behörigheter',
        'next'          => 'Konfigurera miljö',
    ],

    /*
     *
     * Environment page translations.
     *
     */
    'environment' => [
        'menu' => [
            'templateTitle'  => 'Steg 3 | Miljöinställningar',
            'title'          => 'Miljöinställningar',
            'desc'           => 'Välj hur du vill konfigurera applikationens <code>.env</code>-fil.',
            'wizard-button'  => 'Konfiguration via guide',
            'classic-button' => 'Klassisk textredigerare',
        ],
        'wizard' => [
            'templateTitle' => 'Steg 3 | Miljöinställningar | Steg-för-steg-guide',
            'title'         => 'Steg-för-steg-guide för <code>.env</code>',
            'tabs'          => [
                'environment' => 'Miljö',
                'database'    => 'Databas',
                'application' => 'Applikation',
            ],
            'form' => [
                'name_required'                      => 'Ett miljönamn är obligatoriskt.',
                'app_name_label'                     => 'Applikationsnamn',
                'app_name_placeholder'               => 'Applikationsnamn',
                'app_environment_label'              => 'Applikationsmiljö',
                'app_environment_label_local'        => 'Lokal',
                'app_environment_label_developement' => 'Utveckling',
                'app_environment_label_qa'           => 'QA',
                'app_environment_label_production'   => 'Produktion',
                'app_environment_label_other'        => 'Annan',
                'app_environment_placeholder_other'  => 'Ange din miljö...',
                'app_debug_label'                    => 'Felsökningsläge',
                'app_debug_label_true'               => 'Sant',
                'app_debug_label_false'              => 'Falskt',
                'app_log_level_label'                => 'Loggnivå',
                'app_log_level_label_debug'          => 'debug',
                'app_log_level_label_info'           => 'info',
                'app_log_level_label_notice'         => 'notice',
                'app_log_level_label_warning'        => 'warning',
                'app_log_level_label_error'          => 'error',
                'app_log_level_label_critical'       => 'critical',
                'app_log_level_label_alert'          => 'alert',
                'app_log_level_label_emergency'      => 'emergency',
                'app_url_label'                      => 'Applikationens URL',
                'app_url_placeholder'                => 'Applikationens URL',
                'db_connection_label'                => 'Databasanslutning',
                'db_connection_label_mysql'          => 'mysql',
                'db_connection_label_sqlite'         => 'sqlite',
                'db_connection_label_pgsql'          => 'pgsql',
                'db_connection_label_sqlsrv'         => 'sqlsrv',
                'db_host_label'                      => 'Databasvärd',
                'db_host_placeholder'                => 'Databasvärd',
                'db_port_label'                      => 'Databasport',
                'db_port_placeholder'                => 'Databasport',
                'db_name_label'                      => 'Databasnamn',
                'db_name_placeholder'                => 'Databasnamn',
                'db_username_label'                  => 'Användarnamn för databas',
                'db_username_placeholder'            => 'Användarnamn för databas',
                'db_password_label'                  => 'Lösenord för databas',
                'db_password_placeholder'            => 'Lösenord för databas',

                'app_tabs' => [
                    'more_info'                => 'Mer information',
                    'broadcasting_title'       => 'Sändning, cache, session &amp; kö',
                    'broadcasting_label'       => 'Drivrutin för sändning',
                    'broadcasting_placeholder' => 'Drivrutin för sändning',
                    'cache_label'              => 'Drivrutin för cache',
                    'cache_placeholder'        => 'Drivrutin för cache',
                    'session_label'            => 'Drivrutin för session',
                    'session_placeholder'      => 'Drivrutin för session',
                    'queue_label'              => 'Drivrutin för kö',
                    'queue_placeholder'        => 'Drivrutin för kö',
                    'redis_label'              => 'Drivrutin för Redis',
                    'redis_host'               => 'Redis-värd',
                    'redis_password'           => 'Redis-lösenord',
                    'redis_port'               => 'Redis-port',

                    'mail_label'                  => 'E-post',
                    'mail_driver_label'           => 'Drivrutin för e-post',
                    'mail_driver_placeholder'     => 'Drivrutin för e-post',
                    'mail_host_label'             => 'E-postvärd',
                    'mail_host_placeholder'       => 'E-postvärd',
                    'mail_port_label'             => 'E-postport',
                    'mail_port_placeholder'       => 'E-postport',
                    'mail_username_label'         => 'Användarnamn för e-post',
                    'mail_username_placeholder'   => 'Användarnamn för e-post',
                    'mail_password_label'         => 'Lösenord för e-post',
                    'mail_password_placeholder'   => 'Lösenord för e-post',
                    'mail_encryption_label'       => 'E-postkryptering',
                    'mail_encryption_placeholder' => 'E-postkryptering',

                    'pusher_label'                  => 'Pusher',
                    'pusher_app_id_label'           => 'Pusher-app-ID',
                    'pusher_app_id_palceholder'     => 'Pusher-app-ID',
                    'pusher_app_key_label'          => 'Pusher-appnyckel',
                    'pusher_app_key_palceholder'    => 'Pusher-appnyckel',
                    'pusher_app_secret_label'       => 'Pusher-apphemlighet',
                    'pusher_app_secret_palceholder' => 'Pusher-apphemlighet',
                ],
                'buttons' => [
                    'setup_database'    => 'Konfigurera databas',
                    'setup_application' => 'Konfigurera applikation',
                    'install'           => 'Installera',
                ],
            ],
        ],
        'classic' => [
            'templateTitle' => 'Steg 3 | Miljöinställningar | Klassisk redigerare',
            'title'         => 'Klassisk miljöredigerare',
            'save'          => 'Spara .env',
            'back'          => 'Använd formulärguiden',
            'install'       => 'Spara och installera',
        ],
        'success' => 'Inställningarna i din .env-fil har sparats.',
        'errors'  => 'Det gick inte att spara .env-filen. Skapa den manuellt.',
    ],

    'install' => 'Installera',

    /*
     *
     * Installed Log translations.
     *
     */
    'installed' => [
        'success_log_message' => 'FreeScout installerades den ',
    ],

    /*
     *
     * Final page translations.
     *
     */
    'final' => [
        'title'         => 'Installationen är klar',
        'templateTitle' => 'Installationen är klar',
        'finished'      => 'Applikationen har installerats.',
        'migration'     => 'Konsolutdata från migrering &amp; initiering:',
        'console'       => 'Konsolutdata från applikationen:',
        'log'           => 'Post i installationsloggen:',
        'env'           => 'Slutlig .env-fil:',
        'exit'          => 'Klicka här för att avsluta',
    ],

    /*
     *
     * Update specific translations
     *
     */
    'updater' => [
        /*
         *
         * Shared translations.
         *
         */
        'title' => 'FreeScout-uppdatering',

        /*
         *
         * Welcome page translations for update feature.
         *
         */
        'welcome' => [
            'title'   => 'Välkommen till uppdateringen',
            'message' => 'Välkommen till uppdateringsguiden.',
        ],

        /*
         *
         * Welcome page translations for update feature.
         *
         */
        'overview' => [
            'title'           => 'Översikt',
            'message'         => 'Det finns 1 uppdatering.|Det finns :number uppdateringar.',
            'install_updates' => 'Installera uppdateringar',
        ],

        /*
         *
         * Final page translations.
         *
         */
        'final' => [
            'title'    => 'Klar',
            'finished' => 'Applikationens databas har uppdaterats.',
            'exit'     => 'Klicka här för att avsluta',
        ],

        'log' => [
            'success_message' => 'FreeScout uppdaterades den ',
        ],
    ],
];
