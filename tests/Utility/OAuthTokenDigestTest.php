<?php

namespace DreamFactory\Core\McpServer\Tests\Utility;

use DreamFactory\Core\McpServer\Utility\OAuthTokenDigest;
use PHPUnit\Framework\TestCase;

/**
 * Stored form of MCP OAuth access tokens, refresh tokens and codes.
 */
class OAuthTokenDigestTest extends TestCase
{
    private const ISSUED = '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08';

    public function testDigestIsAPrefixedSha256(): void
    {
        $digest = OAuthTokenDigest::of(self::ISSUED);

        $this->assertSame('sha256:' . hash('sha256', self::ISSUED), $digest);
        $this->assertSame(71, strlen($digest), 'fits the 100 character token columns');
        $this->assertTrue(OAuthTokenDigest::isDigest($digest));
        $this->assertFalse(OAuthTokenDigest::isDigest(self::ISSUED));
        $this->assertFalse(OAuthTokenDigest::isDigest(null));
    }

    public function testIssuedValueMatchesItsDigestAndARowStoredAsIssued(): void
    {
        $this->assertSame(
            [OAuthTokenDigest::of(self::ISSUED), self::ISSUED],
            OAuthTokenDigest::lookupValues(self::ISSUED)
        );
    }

    public function testStoredDigestOnlyMatchesItsOwnDigest(): void
    {
        $stored = OAuthTokenDigest::of(self::ISSUED);

        $values = OAuthTokenDigest::lookupValues($stored);

        $this->assertSame([OAuthTokenDigest::of($stored)], $values);
        $this->assertNotContains($stored, $values);
    }

    /**
     * Case-insensitive collations (MySQL, SQL Server) treat these as equal to
     * the stored digest; each matches only its own digest.
     */
    public function testVariantsOfAStoredDigestOnlyMatchTheirOwnDigest(): void
    {
        $hex = hash('sha256', self::ISSUED);
        $variants = [
            'SHA256:' . $hex,
            'Sha256:' . $hex,
            'SHA256:' . strtoupper($hex),
            "\u{FF53}ha256:" . $hex,
            "sha256\u{FF1A}" . $hex,
            "\u{015D}ha256:" . $hex,
            'sha256:' . $hex . ' ',
            strtoupper(self::ISSUED),
            self::ISSUED . ' ',
            self::ISSUED . "\n",
        ];

        foreach ($variants as $presented) {
            $this->assertSame([OAuthTokenDigest::of($presented)], OAuthTokenDigest::lookupValues($presented), $presented);
        }
    }

    public function testMatchesComparesExactBytes(): void
    {
        $digest = OAuthTokenDigest::of(self::ISSUED);
        $hex = substr($digest, strlen(OAuthTokenDigest::PREFIX));

        $this->assertTrue(OAuthTokenDigest::matches($digest, self::ISSUED));
        $this->assertTrue(OAuthTokenDigest::matches(self::ISSUED, self::ISSUED), 'a row stored as issued');

        $this->assertFalse(OAuthTokenDigest::matches($digest, $digest));
        $this->assertFalse(OAuthTokenDigest::matches($digest, 'SHA256:' . $hex));
        $this->assertFalse(OAuthTokenDigest::matches($digest, "\u{FF53}ha256:" . $hex));
        $this->assertFalse(OAuthTokenDigest::matches(self::ISSUED, strtoupper(self::ISSUED)));
        $this->assertFalse(OAuthTokenDigest::matches(strtoupper(self::ISSUED), self::ISSUED));
        $this->assertFalse(OAuthTokenDigest::matches(OAuthTokenDigest::of(strtoupper(self::ISSUED)), self::ISSUED));
        $this->assertFalse(OAuthTokenDigest::matches(null, self::ISSUED));
    }

    public function testStoredFormConvertsValuesStoredAsIssued(): void
    {
        $digest = OAuthTokenDigest::of(self::ISSUED);

        $this->assertSame($digest, OAuthTokenDigest::storedForm(self::ISSUED));
        $this->assertSame($digest, OAuthTokenDigest::storedForm($digest));
        $this->assertNull(OAuthTokenDigest::storedForm(null));
    }
}
