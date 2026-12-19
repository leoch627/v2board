<?php

namespace Tests\Feature\Backup;

use App\Ext\Backup\SigV4;
use Tests\TestCase;

/** Known-answer tests from the AWS documentation (S3 "single chunk" examples and the signing-key example). */
class SigV4Test extends TestCase
{
    const ACCESS = 'AKIAIOSFODNN7EXAMPLE';
    const SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';
    const TIME = 1369353600; // 20130524T000000Z

    private function signature(array $headers): string
    {
        $this->assertMatchesRegularExpression('/Signature=([0-9a-f]{64})$/', $headers['authorization']);
        preg_match('/Signature=([0-9a-f]{64})$/', $headers['authorization'], $m);
        return $m[1];
    }

    public function testSigningKeyExample()
    {
        $signer = new SigV4('AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', 'us-east-1', 'iam');
        $this->assertSame(
            'f4780e2d9f65fa895f9c67b32ce1baf0b0d8a43505a000a1a9e090d414db404d',
            bin2hex($signer->signingKey('20120215'))
        );
    }

    public function testGetObjectExample()
    {
        $signer = new SigV4(self::ACCESS, self::SECRET, 'us-east-1');
        $headers = $signer->sign('GET', 'https://examplebucket.s3.amazonaws.com/test.txt', ['Range' => 'bytes=0-9'], null, self::TIME);
        $this->assertSame('f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $this->signature($headers));
        $this->assertSame(
            'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, '
            . 'SignedHeaders=host;range;x-amz-content-sha256;x-amz-date, '
            . 'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
            $headers['authorization']
        );
        $this->assertSame('20130524T000000Z', $headers['x-amz-date']);
        $this->assertSame(SigV4::EMPTY_PAYLOAD_HASH, $headers['x-amz-content-sha256']);
    }

    public function testPutObjectExample()
    {
        $signer = new SigV4(self::ACCESS, self::SECRET, 'us-east-1');
        $body = 'Welcome to Amazon S3.';
        $headers = $signer->sign('PUT', 'https://examplebucket.s3.amazonaws.com/test%24file.text', [
            'Date' => 'Fri, 24 May 2013 00:00:00 GMT',
            'x-amz-storage-class' => 'REDUCED_REDUNDANCY',
        ], hash('sha256', $body), self::TIME);
        $this->assertSame('44ce7dd67c959e0d3524ffac1771dfbba87d2b6b4b4e99e42034a8b803f8b072', $headers['x-amz-content-sha256']);
        $this->assertSame('98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd', $this->signature($headers));
        $this->assertStringContainsString('SignedHeaders=date;host;x-amz-content-sha256;x-amz-date;x-amz-storage-class,', $headers['authorization']);
    }

    public function testGetBucketLifecycleExample()
    {
        $signer = new SigV4(self::ACCESS, self::SECRET, 'us-east-1');
        $headers = $signer->sign('GET', 'https://examplebucket.s3.amazonaws.com/?lifecycle', [], null, self::TIME);
        $this->assertSame('fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543', $this->signature($headers));
    }

    public function testListObjectsExample()
    {
        $signer = new SigV4(self::ACCESS, self::SECRET, 'us-east-1');
        $headers = $signer->sign('GET', 'https://examplebucket.s3.amazonaws.com/?max-keys=2&prefix=J', [], null, self::TIME);
        $this->assertSame('34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', $this->signature($headers));
        // query order must not matter
        $swapped = $signer->sign('GET', 'https://examplebucket.s3.amazonaws.com/?prefix=J&max-keys=2', [], null, self::TIME);
        $this->assertSame($headers['authorization'], $swapped['authorization']);
    }

    public function testCanonicalEncoding()
    {
        $this->assertSame('/bucket/a%20b/c%2Bd~_.-', SigV4::canonicalUri('/bucket/a%20b/c+d~_.-'));
        $this->assertSame('/', SigV4::canonicalUri(''));
        $this->assertSame('a=1&b=x%2Fy&list-type=2', SigV4::canonicalQuery('list-type=2&b=x/y&a=1'));
        $this->assertSame('', SigV4::canonicalQuery(''));
    }

    public function testPortIsPartOfHost()
    {
        $signer = new SigV4('a', 'b', 'auto');
        $headers = $signer->sign('GET', 'http://127.0.0.1:9000/bucket/key', [], null, self::TIME);
        $this->assertSame('127.0.0.1:9000', $headers['host']);
        $this->assertStringContainsString('/20130524/auto/s3/aws4_request', $headers['authorization']);
    }
}
