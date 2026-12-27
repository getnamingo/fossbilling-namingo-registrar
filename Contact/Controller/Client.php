<?php

/*
 * Namingo Registrar
 *
 * Copyright (c) 2023-2026 Taras Kondratyuk
 * Copyright (c) 2025-2026 Namingo contributors
 * Copyright (c) 2026 Terbora Ltd.
 *
 * Licensed under the Apache License, Version 2.0.
 * May contain portions of FOSSBilling sample modules, also licensed under Apache-2.0.
 * See the LICENSE file for the full license text.
 *
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Contact\Controller;

class Client implements \FOSSBilling\InjectionAwareInterface
{
    protected $di;

    public function setDi(\Pimple\Container|null $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function register(\Box_App &$app): void
    {
        $app->get('/contact', 'get_index', [], static::class);
        $app->post('/contact', 'get_index', [], static::class);
    }

    public function get_index(\Box_App $app)
    {
        $error = '';
        $success = '';

        $domain = trim((string) filter_input(INPUT_GET, 'domain'));
        if (strlen($domain) > 1024) {
            $domain = '';
        }
        if (str_ends_with($domain, '.')) {
            $domain = substr($domain, 0, -1);
        }
        if (preg_match('/[^\x00-\x7f]/', $domain)) {
            $domain = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) ?: '';
        }
        $domain = strtolower($domain);

        if ($domain === '') {
            $error = "Error: You must specify a domain.";
        } elseif (!str_contains($domain, '.') || str_ends_with($domain, '.')
            || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || filter_var($domain, FILTER_VALIDATE_IP)) {
            $domain = '';
            $error = "Error: Invalid domain format.";
        } else {
            // Match the exact local registration first, including multi-label suffixes.
            [$sld, $suffix] = explode('.', $domain, 2);
            $contact = $this->di['db']->getRow(
                'SELECT contact_email, contact_first_name, contact_last_name FROM service_domain WHERE sld = :sld AND tld = :tld',
                ['sld' => $sld, 'tld' => '.' . $suffix]
            );
            if (!$contact) {
                // Only route an initial visit. Never forward a submitted message to another site.
                if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($url = $this->resellerContactUrl($domain)) !== null) {
                    return $app->redirectUrl($url);
                }
                $error = "Error: The specified domain does not exist.";
            }
        }

        if (!$error && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $name = filter_input(INPUT_POST, 'name', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            $email = filter_input(INPUT_POST, 'email', FILTER_VALIDATE_EMAIL);
            $message = filter_input(INPUT_POST, 'message', FILTER_SANITIZE_FULL_SPECIAL_CHARS);

            if ($name && $email && $message) {
                $sender = [
                    'email' => $email,
                    'name' => $name,
                ];
                $recipient = [
                    'email' => $contact['contact_email'],
                    'name' => $contact['contact_first_name'] . ' ' . $contact['contact_last_name'],
                ];

                $mod = $this->di['mod']('email');
                $settings = $mod->getConfig();
                $logEnabled = isset($settings['log_enabled']) && $settings['log_enabled'];
                $transport = $settings['mailer'] ?? 'sendmail';

                $mail = new \FOSSBilling\Mail($sender, $recipient, "Contact Domain Registrant: " . $domain, $message, $transport, $settings['custom_dsn'] ?? null);

                try {
                    $mail->send($settings);
                        
                    if ($logEnabled) {
                        $activityService = $this->di['mod_service']('activity');
                        $activityService->logEmail("Contact Domain Registrant: " . $domain, null, $email, $contact['contact_email'], $message);
                    }
                    $success = 'Your message has been sent successfully.';
                } catch (\Exception $e) {
                    $error = 'Failed to send the message. Please try again later.';
                    $this->di['logger']->setChannel('email')->err($e->getMessage());
                }
            } else {
                $error = 'Please fill in all fields with valid information.';
            }
        }

        return $app->render('mod_contact_index', [
            'domain' => $domain,
            'error' => $error,
            'success' => $success,
        ]);
    }

    private function resellerContactUrl(string $domain): ?string
    {
        $path = getenv('NAMINGO_REGISTRAR_CONFIG') ?: '/opt/registrar/automation/config.php';
        if (!is_readable($path)) {
            return null;
        }

        $config = [];
        try {
            require $path;
        } catch (\Throwable) {
            return null;
        }
        $reseller = $config['rdds']['reseller'] ?? [];
        $iana = filter_var($config['escrow']['ianaID'] ?? null, FILTER_VALIDATE_INT);
        $url = $reseller['contact_url'] ?? '';
        if (($reseller['enabled'] ?? false) !== true || $iana < 1
            || !in_array(strtolower($config['escrow']['backend'] ?? ''), ['foss', 'fossbilling'], true)
            || !is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)
            || parse_url($url, PHP_URL_SCHEME) !== 'https' || strpbrk($url, '?#@') !== false) {
            return null;
        }

        try {
            $imported = $this->di['db']->getCell(
                'SELECT 1 FROM namingo_reseller_rdds WHERE domain = :domain AND iana_id = :iana
                 AND synced_at >= CURRENT_TIMESTAMP - INTERVAL 1 HOUR',
                ['domain' => $domain, 'iana' => $iana]
            );
        } catch (\Exception $e) {
            // RedBean and PDO expose a missing optional table differently.
            $state = $e instanceof \RedBeanPHP\RedException\SQL ? $e->getSQLState() : $e->getCode();
            if ($state !== '42S02') {
                throw $e;
            }

            return null;
        }

        return $imported ? $url . '?domain=' . rawurlencode($domain) : null;
    }
}