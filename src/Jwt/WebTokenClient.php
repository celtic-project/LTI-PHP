<?php
declare(strict_types=1);

namespace ceLTIc\LTI\Jwt;

use Jose\Component\Core;
use Jose\Component\Signature;
use Jose\Component\Signature\JWS;
use Jose\Component\KeyManagement;
use Jose\Component\Checker;
use Jose\Component\Encryption;
use Jose\Component\Encryption\JWE;
use Symfony\Component\Clock\NativeClock;
use ceLTIc\LTI\Util;
use ceLTIc\LTI\Http\HttpMessage;

/**
 * Class to implement the JWT interface using the JWT Framework library from https://github.com/web-token/jwt-framework.
 *
 * @author  Stephen P Vickers <stephen@spvsoftwareproducts.com>
 * @copyright  SPV Software Products
 * @license   GNU Lesser General Public License, version 3 (<http://www.gnu.org/licenses/lgpl.html>)
 */
class WebTokenClient implements ClientInterface
{

    /**
     * Supported signature algorithms.
     */
    public const SUPPORTED_ALGORITHMS = ['RS256', 'RS384', 'RS512', 'ES256', 'ES384', 'ES512'];

    /**
     * Signed JSON web token.
     *
     * @var JWS $jwt
     */
    private ?JWS $jwt = null;

    /**
     * Encrypted JSON web token.
     *
     * @var JWE $jwe
     */
    private ?JWE $jwe = null;

    /**
     * Claims from JWT payload.
     *
     * @var object|null $claims
     */
    private ?object $claims = null;

    /**
     * Headers from last JSON web token.
     *
     * @var array|null $lastHeaders
     */
    private static ?array $lastHeaders = null;

    /**
     * Payload from last JSON web token.
     *
     * @var array|null $lastPayload
     */
    private static ?array $lastPayload = null;

    /**
     * Return an array of supported signature algorithms.
     *
     * @return string[]  Array of algorithm names
     */
    public static function getSupportedAlgorithms(): array
    {
        return self::SUPPORTED_ALGORITHMS;
    }

    /**
     * Check if a JWT is defined.
     *
     * @return bool  True if a JWT is defined
     */
    public function hasJwt(): bool
    {
        return !empty($this->jwt);
    }

    /**
     * Check if a JWT's content is encrypted.
     *
     * @return bool  True if a JWT is encrypted
     */
    public function isEncrypted(): bool
    {
        return !empty($this->jwe);
    }

    /**
     * Load a JWT from a string.
     *
     * @param string $jwtString        JWT string
     * @param string|null $privateKey  Private key in PEM format for decrypting encrypted tokens (optional)
     *
     * @return bool  True if the JWT was successfully loaded
     */
    public function load(string $jwtString, ?string $privateKey = null): bool
    {
        $ok = true;
        $this->jwe = null;
        $this->jwt = null;
        $this->claims = null;
        try {
            $serializer = new Signature\Serializer\CompactSerializer();
            $this->jwt = $serializer->unserialize($jwtString);
        } catch (\Exception | \TypeError $e) {
            $ok = false;
        }
        if (!$ok) {
            try {
                $serializer = new Encryption\Serializer\CompactSerializer();
                $this->jwe = $serializer->unserialize($jwtString);
                $ok = $this->decrypt($privateKey);
            } catch (\Exception | \TypeError $e) {
                $ok = false;
            }
        }
        if ($ok) {
            $this->claims = Util::jsonDecode($this->jwt->getPayload());
        }

        return $ok;
    }

    /**
     * Get the value of the JWE headers.
     *
     * @return array  The value of the JWE headers
     */
    public function getJweHeaders(): array
    {
        if ($this->isEncrypted()) {
            $headers = $this->jwe->getSharedProtectedHeader();
        } else {
            $headers = [];
        }

        return $headers;
    }

    /**
     * Check whether a JWT has a header with the specified name.
     *
     * @param string $name  Header name
     *
     * @return bool  True if the JWT has a header of the specified name
     */
    public function hasHeader(string $name): bool
    {
        if ($this->jwt instanceof Signature\JWS) {
            $ok = $this->jwt->getSignature(0)->hasProtectedHeaderParameter($name);
        } else {
            $ok = false;
        }

        return $ok;
    }

    /**
     * Get the value of the header with the specified name.
     *
     * @param string $name               Header name
     * @param string|null $defaultValue  Default value
     *
     * @return string|null  The value of the header with the specified name, or the default value if it does not exist
     */
    public function getHeader(string $name, ?string $defaultValue = null): ?string
    {
        try {
            $value = $this->jwt->getSignature(0)->getProtectedHeaderParameter($name);
        } catch (\Exception $e) {
            $value = $defaultValue;
        }

        return $value;
    }

    /**
     * Get the value of the headers.
     *
     * @return array|object|null  The value of the headers
     */
    public function getHeaders(): array|object|null
    {
        $headers = null;
        if ($this->jwt instanceof Signature\JWS) {
            $headers = $this->jwt->getSignature(0)->getProtectedHeader();
        }

        return $headers;
    }

    /**
     * Get the value of the headers for the last signed JWT (before any encryption).
     *
     * @return array|object|null  The value of the headers
     */
    public static function getLastHeaders(): array|object|null
    {
        return self::$lastHeaders;
    }

    /**
     * Check whether a JWT has a claim with the specified name.
     *
     * @param string $name  Claim name
     *
     * @return bool  True if the JWT has a claim of the specified name
     */
    public function hasClaim(string $name): bool
    {
        return isset($this->claims->{$name});
    }

    /**
     * Get the value of the claim with the specified name.
     *
     * @param string $name                                           Claim name
     * @param int|float|string|bool|array|object|null $defaultValue  Default value
     *
     * @return int|float|string|bool|array|object|null  The value of the claim with the specified name, or the default value if it does not exist
     */
    public function getClaim(string $name, int|float|string|bool|array|object|null $defaultValue = null): int|float|string|bool|array|object|null
    {
        if ($this->hasClaim($name)) {
            $value = $this->claims->{$name};
        } else {
            $value = $defaultValue;
        }

        return $value;
    }

    /**
     * Get the value of the payload.
     *
     * @return array|object|null  The value of the payload
     */
    public function getPayload(): array|object|null
    {
        return $this->claims;
    }

    /**
     * Get the value of the payload for the last signed JWT (before any encryption).
     *
     * @return array|object|null  The value of the payload
     */
    public static function getLastPayload(): array|object|null
    {
        return self::$lastPayload;
    }

    /**
     * Verify the signature of the JWT.
     *
     * If a new public key is fetched and used to successfully verify the signature, the value of the publicKey parameter is updated.
     *
     * @param string|null &$publicKey  Public key of issuer (passed by reference)
     * @param string|null $jku         JSON Web Key URL of issuer (optional)
     *
     * @return bool  True if the JWT has a valid signature
     */
    public function verifySignature(?string &$publicKey, ?string $jku = null): bool
    {
        $ok = false;
        $hasPublicKey = !empty($publicKey);
        $retry = false;
        $leeway = Jwt::$leeway;
        if (class_exists('Jose\Component\Checker\InternalClock')) {  // Prior to version 4
            $clock = new Checker\InternalClock();
            $issuedAtChecker = new Checker\IssuedAtChecker($leeway, false, $clock);
            $notBeforeChecker = new Checker\NotBeforeChecker($leeway, false, $clock);
            $expirationTimeChecker = new Checker\ExpirationTimeChecker($leeway, false, $clock);
        } else {
            $clock = new NativeClock();
            $issuedAtChecker = new Checker\IssuedAtChecker($clock, $leeway);
            $notBeforeChecker = new Checker\NotBeforeChecker($clock, $leeway);
            $expirationTimeChecker = new Checker\ExpirationTimeChecker($clock, $leeway);
        }
        do {
            try {
                $claimCheckerManager = new Checker\ClaimCheckerManager(
                    [
                    $issuedAtChecker,
                    $notBeforeChecker,
                    $expirationTimeChecker
                    ]
                );
                $claimCheckerManager->check(Util::jsonDecode($this->jwt->getPayload(), true));
                $algorithmManager = new Core\AlgorithmManager([
                    new Signature\Algorithm\RS256(),
                    new Signature\Algorithm\RS384(),
                    new Signature\Algorithm\RS512(),
                    new Signature\Algorithm\ES256(),
                    new Signature\Algorithm\ES384(),
                    new Signature\Algorithm\ES512()
                ]);
                $jwsVerifier = new Signature\JWSVerifier(
                    $algorithmManager
                );
                switch ($this->getHeader('alg')) {
                    case 'RS256':
                    case 'RS384':
                    case 'RS512':
                    case 'ES256':
                    case 'ES384':
                    case 'ES512':
                        if ($this->hasHeader('kid') && ((Jwt::$allowJkuHeader && $this->hasHeader('jku')) || (!empty($jku) && empty($publicKey)))) {
                            if (Jwt::$allowJkuHeader && $this->hasHeader('jku')) {
                                $jwksUrl = $this->getHeader('jku');
                            } else {
                                $jwksUrl = $jku;
                            }
                            $jwks = $this->fetchPublicKey($jwksUrl, $this->getHeader('kid'));
                            if (!method_exists($jwsVerifier, 'verify')) {  // Version 3
                                $ok = $jwsVerifier->verifyWithKeySet($this->jwt, $jwks, 0);
                            } else {  // Version 4+
                                $result = $jwsVerifier->verify($this->jwt, $jwks, 0);
                                $ok = $result->isVerified();
                            }
                            if ($ok) {
                                $publicKey = Util::jsonEncode($jwks->get($this->getHeader('kid'))->all());
                            }
                        } elseif (!empty($publicKey)) {
                            $json = Util::jsonDecode($publicKey, true);  // Check if public key is in PEM or JWK format
                            if (is_null($json)) {
                                $jwk = self::getJwk($publicKey, ['alg' => $this->getHeader('alg'), 'use' => 'sig']);
                            } else {
                                $jwk = new Core\JWK($json);
                            }
                            $ok = $jwsVerifier->verifyWithKey($this->jwt, $jwk, 0);
                        } else {
                            $ok = false;
                        }
                        break;
                }
            } catch (\Exception | \TypeError $e) {
                if (!$retry && $hasPublicKey && !empty($jku)) {
                    Util::logError($e->getMessage() . ' [will retry]');
                } else {
                    Util::logError($e->getMessage());
                }
            }
            if (!$ok) {
                if ($retry) {
                    $retry = false;
                } elseif ($hasPublicKey && !empty($jku)) {
                    $retry = true;
                    $publicKey = null;
                    $hasPublicKey = false;
                }
            }
        } while (!$ok && $retry);

        return $ok;
    }

    /**
     * Sign the JWT.
     *
     * @param array $payload                 Payload
     * @param string $signatureMethod        Signature method
     * @param string $privateKey             Private key in PEM format
     * @param string|null $kid               Key ID (optional)
     * @param string|null $jku               JSON Web Key URL (optional)
     * @param string|null $encryptionMethod  Encryption method (optional)
     * @param string|null $publicKey         Public key of recipient for content encryption (optional)
     *
     * @return string  Signed JWT
     * @throws Exception
     */
    public static function sign(array $payload, string $signatureMethod, string $privateKey, ?string $kid = null,
        ?string $jku = null, ?string $encryptionMethod = null, ?string $publicKey = null): string
    {
        $jwk = self::getJwk($privateKey, ['alg' => $signatureMethod, 'use' => 'sig']);
        $headers = ['typ' => 'JWT', 'alg' => $signatureMethod];
        if (!empty($kid)) {
            $headers['kid'] = $kid;
            if (!empty($jku)) {
                $headers['jku'] = $jku;
            }
        }
        $algorithmManager = new Core\AlgorithmManager(
            [
            new Signature\Algorithm\RS256(),
            new Signature\Algorithm\RS384(),
            new Signature\Algorithm\RS512(),
            new Signature\Algorithm\ES256(),
            new Signature\Algorithm\ES384(),
            new Signature\Algorithm\ES512()
            ]
        );
        $jwsBuilder = new Signature\JWSBuilder($algorithmManager);
        $jsonPayload = Util::jsonEncode($payload);
        if (method_exists($jwsBuilder, 'create')) {  // Version 4 or earlier
            $jwsBuilder = $jwsBuilder->create();
        }
        $jws = $jwsBuilder->withPayload($jsonPayload)
            ->addSignature($jwk, $headers)
            ->build();
        $serializer = new Signature\Serializer\CompactSerializer();
        $jwt = $serializer->serialize($jws);
        if (!empty($encryptionMethod)) {
            if (!empty($publicKey)) {
                $keyEnc = 'RSA-OAEP-256';
                if (class_exists('Jose\Component\Encryption\Compression\CompressionMethodManager')) {  // Prior to version 4
                    $jwk = self::getJwk($publicKey, ['alg' => $keyEnc, 'use' => 'enc', 'zip' => 'DEF']);
                    $keyEncryptionAlgorithmManager = new Core\AlgorithmManager([new Encryption\Algorithm\KeyEncryption\RSAOAEP256()]);
                    $contentEncryptionAlgorithmManager = new Core\AlgorithmManager(
                        [
                        new Encryption\Algorithm\ContentEncryption\A128CBCHS256(),
                        new Encryption\Algorithm\ContentEncryption\A192CBCHS384(),
                        new Encryption\Algorithm\ContentEncryption\A256CBCHS512(),
                        ]
                    );
                    $compressionMethodManager = new Encryption\Compression\CompressionMethodManager([new Encryption\Compression\Deflate()]);
                    $jweBuilder = new Encryption\JWEBuilder($keyEncryptionAlgorithmManager, $contentEncryptionAlgorithmManager,
                        $compressionMethodManager);
                    if (method_exists($jweBuilder, 'create')) {  // Version 4 or earlier
                        $jweBuilder = $jweBuilder->create();
                    }
                    $jwe = $jweBuilder->withPayload($jwt)
                        ->withSharedProtectedHeader(['alg' => $keyEnc, 'enc' => $encryptionMethod, 'zip' => 'DEF'])
                        ->addRecipient($jwk)
                        ->build();
                } else {
                    $jwk = self::getJwk($publicKey, ['alg' => $keyEnc, 'use' => 'enc']);
                    if (method_exists('Jose\Component\Encryption\JWEBuilder', 'create')) {  // Version 4 or earlier
                        $encryptionAlgorithmManager = new Core\AlgorithmManager([
                            new Encryption\Algorithm\KeyEncryption\RSAOAEP256(),
                            new Encryption\Algorithm\ContentEncryption\A128CBCHS256(),
                            new Encryption\Algorithm\ContentEncryption\A192CBCHS384(),
                            new Encryption\Algorithm\ContentEncryption\A256CBCHS512(),
                            ]
                        );
                        $jweBuilder = (new Encryption\JWEBuilder($encryptionAlgorithmManager))->create();
                    } else {
                        $encryptionAlgorithmManager = new Core\AlgorithmManager([
                            new Encryption\Algorithm\KeyEncryption\RSAOAEP256(),
                            ]
                        );
                        $contentAlgorithmManager = new Core\AlgorithmManager([
                            new Encryption\Algorithm\ContentEncryption\A128CBCHS256(),
                            new Encryption\Algorithm\ContentEncryption\A192CBCHS384(),
                            new Encryption\Algorithm\ContentEncryption\A256CBCHS512(),
                            ]
                        );
                        $jweBuilder = new Encryption\JWEBuilder($encryptionAlgorithmManager, $contentAlgorithmManager);
                    }
                    $jwe = $jweBuilder->withPayload($jwt)
                        ->withSharedProtectedHeader(['alg' => $keyEnc, 'enc' => $encryptionMethod])
                        ->addRecipient($jwk)
                        ->build();
                }
                $serializer = new Encryption\Serializer\CompactSerializer();
                $jwt = $serializer->serialize($jwe);
            } else {
                $errorMessage = 'No public key provided for encrypting JWT content';
                Util::logError($errorMessage);
                throw new \Exception($errorMessage);
            }
        }
        self::$lastHeaders = $headers;
        self::$lastPayload = $payload;

        return $jwt;
    }

    /**
     * Generate a new private key in PEM format.
     *
     * @param string $signatureMethod  Signature method
     *
     * @return string|null  Key in PEM format
     */
    public static function generateKey(string $signatureMethod = 'RS256'): ?string
    {
        return FirebaseClient::generateKey($signatureMethod);
    }

    /**
     * Get the public key for a private key.
     *
     * @param string $privateKey  Private key in PEM format
     *
     * @return string|null  Public key in PEM format
     */
    public static function getPublicKey(string $privateKey): ?string
    {
        return FirebaseClient::getPublicKey($privateKey);
    }

    /**
     * Get the public JWKS from a key in PEM format.
     *
     * @param string $pemKey           Private or public key in PEM format
     * @param string $signatureMethod  Signature method
     * @param string|null $kid         Key ID (optional)
     *
     * @return array  JWKS keys
     */
    public static function getJWKS(string $pemKey, string $signatureMethod, ?string $kid = null): array
    {
        $keys['keys'] = [];
        $additionalValues = ['alg' => $signatureMethod, 'use' => 'sig'];
        if (!empty($kid)) {
            $additionalValues['kid'] = $kid;
        }
        try {
            if (str_starts_with($signatureMethod, 'RS')) {
                if (!method_exists('\Jose\Component\KeyManagement\JWKFactory', 'fromKey')) {  // Version 4 or earlier
                    $jwk = KeyManagement\JWKFactory::createFromKey($pemKey, null, $additionalValues);
                } else {
                    $jwkFactory = new KeyManagement\JWKFactory();
                    $jwk = $jwkFactory->fromKey($pemKey, null, $additionalValues);
                }
                $jwk = $jwk->toPublic();
                $rsa = KeyManagement\KeyConverter\RSAKey::createFromJWK($jwk);
                $key = $rsa::toPublic($rsa);
                $keys['keys'][] = $key->toArray();
            } elseif (str_starts_with($signatureMethod, 'ES')) {
                $jwk = KeyManagement\KeyConverter\ECKey::createFromPEM($pemKey);
                $key = $jwk::toPublic($jwk);
                $keys['keys'][] = array_merge($additionalValues, $key->toArray());
            }
        } catch (\Exception $e) {

        }

        return $keys;
    }

###
###  PRIVATE METHODS
###

    /**
     * Decrypt the JWT.
     *
     * @param string $privateKey  Private key in PEM format
     *
     * @return bool  True if successful
     */
    private function decrypt(string $privateKey): bool
    {
        $ok = false;
        if ($this->jwe) {
            $keyEnc = $this->jwe->getSharedProtectedHeaderParameter('alg');
            $additionalValues = ['alg' => $keyEnc, 'use' => 'enc'];
            if (!method_exists('\Jose\Component\KeyManagement\JWKFactory', 'fromKey')) {  // Version 4 or earlier
                $jwk = KeyManagement\JWKFactory::createFromKey($privateKey, null, $additionalValues);
            } else {
                $jwkFactory = new KeyManagement\JWKFactory();
                $jwk = $jwkFactory->fromKey($privateKey, null, $additionalValues);
            }
            if (class_exists('Jose\Component\Encryption\Compression\CompressionMethodManager')) {  // Prior to version 4
                $keyEncryptionAlgorithmManager = new Core\AlgorithmManager([new Encryption\Algorithm\KeyEncryption\RSAOAEP256()]);
                $contentEncryptionAlgorithmManager = new Core\AlgorithmManager(
                    [
                    new Encryption\Algorithm\ContentEncryption\A128CBCHS256(),
                    new Encryption\Algorithm\ContentEncryption\A192CBCHS384(),
                    new Encryption\Algorithm\ContentEncryption\A256CBCHS512()
                    ]
                );
                $compressionMethodManager = new Encryption\Compression\CompressionMethodManager([new Encryption\Compression\Deflate()]);
                $jweDecrypter = new Encryption\JWEDecrypter($keyEncryptionAlgorithmManager, $contentEncryptionAlgorithmManager,
                    $compressionMethodManager);
                $ok = $jweDecrypter->decryptUsingKey($this->jwe, $jwk, 0);
            } elseif (method_exists('Jose\Component\Encryption\JWEBuilder', 'create')) {  // Version 4 or earlier
                $encryptionAlgorithmManager = new Core\AlgorithmManager(
                    [
                    new Encryption\Algorithm\KeyEncryption\RSAOAEP256(),
                    new Encryption\Algorithm\ContentEncryption\A128CBCHS256(),
                    new Encryption\Algorithm\ContentEncryption\A192CBCHS384(),
                    new Encryption\Algorithm\ContentEncryption\A256CBCHS512()
                    ]
                );
                $jweDecrypter = new Encryption\JWEDecrypter($encryptionAlgorithmManager);
                $ok = $jweDecrypter->decryptUsingKey($this->jwe, $jwk, 0);
            } else {  // Version 5
                $keyAlgorithmManager = new Core\AlgorithmManager(
                    [
                    new Encryption\Algorithm\KeyEncryption\RSAOAEP256(),
                    ]
                );
                $contentAlgorithmManager = new Core\AlgorithmManager(
                    [
                    new Encryption\Algorithm\ContentEncryption\A128CBCHS256(),
                    new Encryption\Algorithm\ContentEncryption\A192CBCHS384(),
                    new Encryption\Algorithm\ContentEncryption\A256CBCHS512()
                    ]
                );
                $jweDecrypter = new Encryption\JWEDecrypter($keyAlgorithmManager, $contentAlgorithmManager);
                $decrypterResult = $jweDecrypter->decrypt($this->jwe, $jwk, 0);
                $ok = $decrypterResult->isDecrypted();
                $this->jwe = $decrypterResult->getJwe();
            }

            if ($ok) {
                try {
                    $jwt = $this->jwe->getPayload();
                    $serializer = new Signature\Serializer\CompactSerializer();
                    $this->jwt = $serializer->unserialize($jwt);
                    $ok = true;
                } catch (\Exception $e) {
                    $ok = false;
                    Util::logError($e->getMessage());
                }
            }
        }

        return $ok;
    }

    /**
     * Get the JWK from a key in PEM or JWK format.
     *
     * @param string   $key               Private or public key in PEM or JWK format
     * @param string[] $additionalValues  Additional values for key
     *
     * @return JWK  Key
     */
    private static function getJwk(string $key, array $additionalValues): Core\JWK
    {
        $keyValues = Util::jsonDecode($key, true);
        if (!is_array($keyValues)) {
            if (!method_exists('\Jose\Component\KeyManagement\JWKFactory', 'fromKey')) {  // Version 4 or earlier
                $jwk = KeyManagement\JWKFactory::createFromKey($key, null, $additionalValues);
            } else {
                $jwkFactory = new KeyManagement\JWKFactory();
                $jwk = $jwkFactory->fromKey($key, null, $additionalValues);
            }
        } else {
            $keyValues = array_merge($keyValues, $additionalValues);
            $jwk = new Core\JWK($keyValues);
        }

        return $jwk;
    }

    /**
     * Fetch the public keys from a URL.
     *
     * @param string $jku  Endpoint for retrieving JSON web keys
     * @param string $kid  Key ID
     *
     * @return array    Array of keys
     */
    private function fetchPublicKey(string $jku, string $kid): Core\JWKSet
    {
        $publicKey = null;
        $http = new HttpMessage($jku);
        if ($http->send()) {
            $keys = Core\Util\JsonConverter::decode($http->response);
            foreach ($keys['keys'] as $id => $key) {
                if (!isset($key['kid']) || ($key['kid'] !== $kid)) {
                    unset($keys['keys'][$id]);
                }
            }
            $publicKey = Core\JWKSet::createFromKeyData($keys);
        }

        return $publicKey;
    }

}
