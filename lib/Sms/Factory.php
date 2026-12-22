<?php
namespace FreePBX\modules\Opencallback\Sms;

class Factory
{
    /** The providers a settings page can offer: key => name. */
    public static function providers()
    {
        return ['' => 'None', 'twilio' => 'Twilio', 'http' => 'Other service (web address)', 'log' => 'Practice (send nothing)'];
    }

    /**
     * @param array $settings the module's settings (sms_provider and the provider's own keys)
     * @return ProviderInterface|null null when texts are not set up
     */
    public static function make(array $settings, ?callable $http = null)
    {
        $kind = $settings['sms_provider'] ?? '';
        if ($kind === 'twilio') {
            if (empty($settings['twilio_account_sid']) || empty($settings['twilio_secret'])) {
                return null;
            }
            return new Twilio(['account_sid' => $settings['twilio_account_sid'], 'key_sid' => $settings['twilio_key_sid'] ?? '',
                'secret' => $settings['twilio_secret']], $http);
        }
        if ($kind === 'http') {
            if (empty($settings['http_url'])) {
                return null;
            }
            return new HttpProvider(['url' => $settings['http_url'], 'auth_header' => $settings['http_auth_header'] ?? ''], $http);
        }
        return $kind === 'log' ? new LogProvider() : null;
    }
}
