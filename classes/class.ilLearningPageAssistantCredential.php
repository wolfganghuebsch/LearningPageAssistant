<?php

declare(strict_types=1);

/**
 * API keys of the AI connections, stored encrypted in the settings of the plugin.
 *
 * The encryption key comes from the environment variable XLPA_CONFIG_KEY (64 hex characters) or, without it, from
 * the key file xlpa_config.key in the data directory of ILIAS, which the plugin creates itself on first use. It is never
 * in the database, so that a copy of the database alone does not reveal the API keys. Each connection has its own
 * setting (see ilLearningPageAssistantConnections::keyField()); load() without a field uses the active connection.
 */
class ilLearningPageAssistantCredential
{
    /** Setting of the single key of plugin versions before 1.7; it is taken over by the first connection. */
    public const LEGACY_FIELD = 'openai_api_key';

    private static function encryptionKey(): ?string
    {
        // XLPA_CONFIG_KEY is the current name of the variable. SCHULASSISTENZ_CONFIG_KEY is the name used by
        // earlier versions; it is still read, so that servers that have not been switched over keep working.
        $secret = getenv('XLPA_CONFIG_KEY');
        if (!is_string($secret) || $secret === '') {
            $secret = getenv('SCHULASSISTENZ_CONFIG_KEY');
        }
        if (!is_string($secret) || $secret === '') {
            $secret = self::keyFileSecret();
        }
        return extension_loaded('sodium') && is_string($secret) && preg_match('/\A[0-9a-fA-F]{64}\z/', $secret)
            ? hex2bin($secret)
            : null;
    }

    /**
     * The key of the key file in the data directory of ILIAS (outside the web directory); created with a random key
     * when it does not exist yet. Null when the directory is not writable.
     */
    private static function keyFileSecret(): ?string
    {
        $file = rtrim(ilFileUtils::getDataDir(), '/') . '/xlpa_config.key';
        if (is_file($file)) {
            $secret = trim((string) @file_get_contents($file));
            return $secret !== '' ? $secret : null;
        }
        $secret = bin2hex(random_bytes(32));
        $handle = @fopen($file, 'x');
        if ($handle === false) {
            // Another request may have just created it.
            return is_file($file) ? (trim((string) @file_get_contents($file)) ?: null) : null;
        }
        fwrite($handle, $secret);
        fclose($handle);
        @chmod($file, 0600);
        return $secret;
    }

    /** The API key stored in a setting, or of the active connection if no setting is given. */
    public static function load(?string $field = null): ?string
    {
        $field ??= ilLearningPageAssistantConnections::keyField(ilLearningPageAssistantConnections::active()['id']);
        $key = self::encryptionKey();
        $stored = base64_decode(ilLearningPageAssistantPlugin::settings()->get($field, ''), true);
        if ($key === null || $stored === false || strlen($stored) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $length = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $value = sodium_crypto_secretbox_open(substr($stored, $length), substr($stored, 0, $length), $key);
        return $value === false ? null : $value;
    }

    /**
     * The stored key shortened as the services list it under "Secret key" (e.g. "sk-…XC4A"), so that the administration
     * can tell which key is stored; null without a key.
     */
    public static function hint(?string $field = null): ?string
    {
        $value = self::load($field);
        if ($value === null) {
            return null;
        }
        if (strlen($value) < 12) {
            return '…';
        }
        return (preg_match('/^[a-z]+-/i', $value, $match) ? $match[0] : '') . '…' . substr($value, -4);
    }

    /** Stores an API key encrypted in a setting; false if the server has no encryption key. */
    public static function save(string $value, string $field): bool
    {
        $key = self::encryptionKey();
        if ($key === null) {
            return false;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        ilLearningPageAssistantPlugin::settings()->set($field, base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, $key)));
        return true;
    }
}
