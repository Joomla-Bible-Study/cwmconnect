<?php

/**
 * @package    Cwmconnect.Admin
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @link       https://www.christianwebministries.org
 */

declare(strict_types=1);

namespace CWM\Component\Cwmconnect\Administrator\Field;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use CWM\Component\Cwmconnect\Administrator\Service\Pc\Client;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Form\Field\CheckboxesField;
use Joomla\CMS\HTML\HTMLHelper;

/**
 * Custom form field that fetches membership types from the Planning Center
 * API and renders them as checkboxes. Falls back to a static list if the
 * API is unreachable or PC is not configured.
 *
 * @since  2.0.0
 */
class PcMembershipStatusField extends CheckboxesField
{
    /** @since 2.0.0 */
    protected $type = 'PcMembershipStatus';

    /**
     * @return  array
     *
     * @since   2.0.0
     */
    protected function getOptions(): array
    {
        $options  = [];
        $statuses = $this->fetchFromPc();

        foreach ($statuses as $status) {
            $option = HTMLHelper::_('select.option', $status, $status);

            // `joomla.form.field.checkboxes` reads `$option->checked` directly
            // rather than through empty(), so an option built straight from
            // select.option — which only sets value and text — raises
            // "Undefined property: stdClass::$checked" once per option.
            // ListField sets this when it builds options from XML; options
            // added here have to do the same. Always false: nothing is ticked
            // by default, and an unset membership filter means "sync everyone".
            $option->checked = false;

            $options[] = $option;
        }

        return array_merge(parent::getOptions(), $options);
    }

    /**
     * Fetch membership type values from the PC API.
     *
     * @return  list<string>
     *
     * @since   2.0.0
     */
    private function fetchFromPc(): array
    {
        $params = ComponentHelper::getParams('com_cwmconnect');
        $appId  = (string) $params->get('pc_application_id', '');
        $secret = (string) $params->get('pc_personal_access_token', '');

        if ($appId === '' || $secret === '') {
            return self::FALLBACK;
        }

        try {
            $http     = Client::createHttp();
            $headers  = [
                'Authorization'     => 'Basic ' . base64_encode($appId . ':' . $secret),
                'Accept'            => 'application/json',
                'X-PCO-API-Version' => '2025-11-10',
            ];

            $response = $http->get(
                Client::configuredBaseUrl() . '/people/v2/membership_types',
                $headers,
                10,
            );

            if ((int) $response->code !== 200) {
                return self::FALLBACK;
            }

            $decoded = json_decode($response->body, true);
            $values  = [];

            foreach ($decoded['data'] ?? [] as $item) {
                $value = (string) ($item['attributes']['value'] ?? '');

                if ($value !== '') {
                    $values[] = $value;
                }
            }

            return $values !== [] ? $values : self::FALLBACK;
        } catch (\Throwable) {
            return self::FALLBACK;
        }
    }

    /**
     * Static fallback when PC is not configured or unreachable.
     *
     * @var    list<string>
     * @since  2.0.0
     */
    private const FALLBACK = [
        'Member',
        'Regular Attender',
        'Visitor',
        'Participant',
    ];
}
