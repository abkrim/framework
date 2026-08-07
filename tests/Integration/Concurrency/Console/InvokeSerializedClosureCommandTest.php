<?php

namespace Illuminate\Tests\Integration\Concurrency\Console;

use Illuminate\Concurrency\Console\InvokeSerializedClosureCommand;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Laravel\SerializableClosure\SerializableClosure;
use Orchestra\Testbench\TestCase;
use PDOException;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

class CustomParameterException extends RuntimeException
{
    public function __construct(
        public string $customParam,
        string $message = '',
    ) {
        parent::__construct($message ?: "Exception with param: {$customParam}");
    }
}

class InvokeSerializedClosureCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app[Kernel::class]->registerCommand(new InvokeSerializedClosureCommand);
    }

    public function testItCanInvokeSerializedClosureFromArgument()
    {
        // Create a simple closure and serialize it
        $closure = fn () => 'Hello, World!';
        $serialized = serialize(new SerializableClosure($closure));

        // Create a new output buffer
        $output = new BufferedOutput;

        // Call the command with the serialized closure
        Artisan::call('invoke-serialized-closure', [
            'code' => $serialized,
        ], $output);

        // Get the output and decode it
        $result = json_decode($output->fetch(), true);

        // Verify the result
        $this->assertTrue($result['successful']);
        $this->assertSame('Hello, World!', unserialize($result['result']));
    }

    public function testItCanInvokeSerializedClosureFromEnvironment()
    {
        // Create a simple closure and serialize it
        $closure = fn () => 'From Environment';
        $serialized = serialize(new SerializableClosure($closure));

        // Set the environment variable
        $_SERVER['LARAVEL_INVOKABLE_CLOSURE'] = base64_encode($serialized);

        // Create a new output buffer
        $output = new BufferedOutput;

        // Call the command without arguments
        Artisan::call('invoke-serialized-closure', [], $output);

        // Get the output and decode it
        $result = json_decode($output->fetch(), true);

        // Verify the result
        $this->assertTrue($result['successful']);
        $this->assertSame('From Environment', unserialize($result['result']));

        // Clean up
        unset($_SERVER['LARAVEL_INVOKABLE_CLOSURE']);
    }

    public function testItReturnsNullWhenNoClosureIsProvided()
    {
        // Create a new output buffer
        $output = new BufferedOutput;

        // Call the command without arguments
        Artisan::call('invoke-serialized-closure', [], $output);

        // Get the output and decode it
        $result = json_decode($output->fetch(), true);

        // Verify the result
        $this->assertTrue($result['successful']);
        $this->assertNull(unserialize($result['result']));
    }

    public function testItHandlesExceptionsGracefully()
    {
        // Create a closure that throws an exception
        $closure = fn () => throw new RuntimeException('Test exception');
        $serialized = serialize(new SerializableClosure($closure));

        // Create a new output buffer
        $output = new BufferedOutput;

        // Call the command with the serialized closure
        Artisan::call('invoke-serialized-closure', [
            'code' => $serialized,
        ], $output);

        // Get the output and decode it
        $result = json_decode($output->fetch(), true);

        // Verify the exception was caught
        $this->assertFalse($result['successful']);
        $this->assertSame('RuntimeException', $result['exception']);
        $this->assertSame('Test exception', $result['message']);
    }

    public function testItHandlesCustomExceptionWithParameters()
    {
        // Create a closure that throws an exception with parameters
        $closure = fn () => throw new CustomParameterException('Test param');
        $serialized = serialize(new SerializableClosure($closure));

        // Create a new output buffer
        $output = new BufferedOutput;

        // Call the command with the serialized closure
        Artisan::call('invoke-serialized-closure', [
            'code' => $serialized,
        ], $output);

        // Get the output and decode it
        $result = json_decode($output->fetch(), true);

        // Verify the exception was caught and parameters were captured
        $this->assertFalse($result['successful']);
        $this->assertArrayHasKey('parameters', $result);
        $this->assertSame('Test param', $result['parameters']['customParam'] ?? null);
    }

    public function testItCapturesNonPublicConstructorParameters()
    {
        // Create a closure that throws an exception with protected properties
        $closure = fn () => throw new QueryException(
            'mariadb',
            'select * from "users" where "id" = ?',
            [1],
            new PDOException('SQLSTATE[42S02]: Base table or view not found', 1146),
        );
        $serialized = serialize(new SerializableClosure($closure));

        // Create a new output buffer
        $output = new BufferedOutput;

        // Call the command with the serialized closure
        Artisan::call('invoke-serialized-closure', [
            'code' => $serialized,
        ], $output);

        // Get the output and decode it
        $result = json_decode($output->fetch(), true);

        // Verify the non-public constructor parameters were captured
        $this->assertFalse($result['successful']);
        $this->assertSame(QueryException::class, $result['exception']);
        $this->assertTrue($result['reconstructable']);
        $this->assertSame('mariadb', $result['parameters']['connectionName']);
        $this->assertSame('select * from "users" where "id" = ?', $result['parameters']['sql']);
        $this->assertSame([1], $result['parameters']['bindings']);
        $this->assertSame(PDOException::class, $result['parameters']['previous']['exception']);
        $this->assertSame('SQLSTATE[42S02]: Base table or view not found', $result['parameters']['previous']['message']);
    }

    public function testItMarksExceptionsWithUncapturableParametersAsNotReconstructable()
    {
        // Create a closure that throws an exception whose constructor
        // parameters are not stored on the exception instance
        $closure = fn () => throw new UncapturableParameterException('secret-token');
        $serialized = serialize(new SerializableClosure($closure));

        // Create a new output buffer
        $output = new BufferedOutput;

        // Call the command with the serialized closure
        Artisan::call('invoke-serialized-closure', [
            'code' => $serialized,
        ], $output);

        // Get the output and decode it
        $result = json_decode($output->fetch(), true);

        // Verify the exception was flagged as not reconstructable
        $this->assertFalse($result['successful']);
        $this->assertFalse($result['reconstructable']);
        $this->assertSame(UncapturableParameterException::class, $result['exception']);
        $this->assertSame('Authentication failed', $result['message']);
    }
}

class UncapturableParameterException extends RuntimeException
{
    public function __construct(string $token)
    {
        parent::__construct('Authentication failed');
    }
}
