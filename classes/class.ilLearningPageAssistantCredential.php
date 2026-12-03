<?php

declare(strict_types=1);

class ilLearningPageAssistantCredential
{
    private const FIELD = 'openai_api_key';

    private static function encryptionKey(): ?string
    {
        // XLPA_CONFIG_KEY is the current name of the variable. SCHULASSISTENZ_CONFIG_KEY is the name used by
        // earlier versions; it is still read, so that servers that have not been switched over keep working.
        $secret = getenv('XLPA_CONFIG_KEY');
        if (!is_string($secret) || $secret === '') {
            $secret = getenv('SCHULASSISTENZ_CONFIG_KEY');
        }
        return extension_loaded('sodium') && is_string($secret) && preg_match('/\A[0-9a-fA-F]{64}\z/', $secret)
            ? hex2bin($secret)
            : null;
    }

    public static function load(): ?string
    {
        $key = self::encryptionKey();
        $stored = base64_decode(ilLearningPageAssistantPlugin::settings()->get(self::FIELD, ''), true);
        if ($key === null || $stored === false || strlen($stored) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            return null;
        }
        $length = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $value = sodium_crypto_secretbox_open(substr($stored, $length), substr($stored, 0, $length), $key);
        return $value === false ? null : $value;
    }

    public static function save(string $value): bool
    {
        $key = self::encryptionKey();
        if ($key === null) {
            return false;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        ilLearningPageAssistantPlugin::settings()->set(self::FIELD, base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, $key)));
        return true;
    }
}
