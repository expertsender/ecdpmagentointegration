<?php
/**
 * @author Endora
 * @copyright Copyright (c) Endora (https://endora.software)
 * @package ExpertSender_Ecdp
 */

namespace ExpertSender\Ecdp\Test\Unit\Model;

use ExpertSender\Ecdp\Exception\SyncException;
use ExpertSender\Ecdp\Exception\TransportException;
use ExpertSender\Ecdp\Model\Config;
use ExpertSender\Ecdp\Model\HttpClient;
use Magento\Framework\Serialize\SerializerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A curl failure (Curl::doError() throws \Exception) becomes a TransportException; no network is used.
 */
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
class HttpClientTest extends TestCase
{
    /**
     * @param \Exception $failure
     * @return HttpClient|\PHPUnit\Framework\MockObject\MockObject
     */
    private function client(\Exception $failure)
    {
        $client = $this->createPartialMock(HttpClient::class, ['makeRequest']);
        $client->method('makeRequest')->willThrowException($failure);

        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->method('serialize')->willReturn('{"data":[]}');
        $config = $this->createMock(Config::class);
        $config->method('getApiKey')->willReturn('test-key');

        foreach (['config' => $config, 'serializer' => $serializer, 'logger' => $this->createMock(LoggerInterface::class)]
            as $name => $value) {
            $property = new \ReflectionProperty(HttpClient::class, $name);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($client, $value);
        }

        return $client;
    }

    /**
     * @return array
     */
    public static function methodProvider(): array
    {
        return [
            'post' => ['makePost'],
            'put' => ['makePut'],
            'get' => ['makeGet']
        ];
    }

    /**
     * @dataProvider methodProvider
     * @param string $method
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('methodProvider')]
    public function testCurlFailureBecomesTransportException($method): void
    {
        $failure = new \Exception('Could not resolve host: api.ecdp.test');
        $client = $this->client($failure);

        try {
            if ('makeGet' === $method) {
                $client->makeGet('https://api.ecdp.test/orders', 1);
            } else {
                $client->$method('https://api.ecdp.test/orders', ['data' => []], 1);
            }
            $this->fail('TransportException expected');
        } catch (TransportException $ex) {
            $this->assertSame(SyncException::REASON_TRANSPORT_ERROR, $ex->getReason());
            $this->assertSame(
                [
                    'reason' => SyncException::REASON_TRANSPORT_ERROR,
                    'error' => 'Could not resolve host: api.ecdp.test'
                ],
                $ex->getContext()
            );
            $this->assertSame($failure, $ex->getPrevious());
            $this->assertNotFalse(strpos($ex->getMessage(), 'Could not resolve host'));
        }
    }

    /**
     * A completed request raises no deprecation (PHP 8.5 deprecates curl_close(); Magento turns E_DEPRECATED
     * into an exception, which used to fail every call after the request had been sent). Uses a local file:// URI.
     */
    public function testCompletedRequestRaisesNoDeprecation(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ecdp');
        file_put_contents($file, 'ok');

        $class = new \ReflectionClass(HttpClient::class);
        $client = $class->newInstanceWithoutConstructor();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('debug');
        $property = $class->getProperty('logger');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($client, $logger);
        $makeRequest = $class->getMethod('makeRequest');
        if (PHP_VERSION_ID < 80100) {
            $makeRequest->setAccessible(true);
        }

        set_error_handler(
            function ($severity, $message) {
                throw new \ErrorException($message, 0, $severity);
            },
            E_DEPRECATED | E_USER_DEPRECATED
        );
        try {
            $makeRequest->invoke($client, 'GET', 'file://' . $file, []);
        } finally {
            restore_error_handler();
            unlink($file);
        }

        $this->assertSame('ok', $client->getBody());
    }
}
