<?php

namespace Razorpay\Tests;

use Razorpay\Api\Errors\SignatureVerificationError;
use Razorpay\Api\Utility;

class UtilityTest extends TestCase
{
    /**
     * An empty or null secret has no secret material in it, so anyone who can
     * compute the payload can also compute the HMAC. Verification must fail
     * closed instead of comparing against a publicly derivable signature.
     */
    public static function emptySecretProvider()
    {
        return array(
            'empty string'     => array(''),
            'null'             => array(null),
            'non-string int'   => array(0),
            'non-string array' => array(array()),
        );
    }

    /**
     * A "0" secret is unusual but non-empty, so it must still verify rather
     * than being swept up by a loose empty() check.
     */
    public function testVerifySignatureAcceptsZeroStringSecret()
    {
        $payload = 'order_IEIaMR65cu6nz3|pay_IH4NVgf4Dreq1l';
        $signature = hash_hmac(Utility::SHA256, $payload, '0');

        $this->assertNull((new Utility())->verifySignature($payload, $signature, '0'));
    }

    /**
     * @dataProvider emptySecretProvider
     */
    public function testVerifySignatureRejectsEmptySecret($secret)
    {
        $payload = 'order_IEIaMR65cu6nz3|pay_IH4NVgf4Dreq1l';

        // Use a dummy signature. The test verifies that our guard rejects
        // empty/null/non-string secrets before attempting HMAC computation.
        // On PHP 8, hash_hmac() throws ValueError for empty key, but our
        // guard should reject before reaching hash_hmac().
        $signature = 'dummy_signature_for_test';

        $this->expectException(SignatureVerificationError::class);

        (new Utility())->verifySignature($payload, $signature, $secret);
    }

    /**
     * Pins existing behaviour: a correct signature over a real secret still
     * verifies, and returns void rather than throwing.
     */
    public function testVerifySignatureAcceptsValidSignatureWithRealSecret()
    {
        $payload = 'order_IEIaMR65cu6nz3|pay_IH4NVgf4Dreq1l';
        $secret = 'test_secret_value';
        $signature = hash_hmac(Utility::SHA256, $payload, $secret);

        $this->assertNull((new Utility())->verifySignature($payload, $signature, $secret));
    }

    /**
     * Pins existing behaviour: a wrong signature over a real secret still throws.
     */
    public function testVerifySignatureRejectsIncorrectSignature()
    {
        $payload = 'order_IEIaMR65cu6nz3|pay_IH4NVgf4Dreq1l';

        $this->expectException(SignatureVerificationError::class);

        (new Utility())->verifySignature($payload, str_repeat('a', 64), 'test_secret_value');
    }
}
