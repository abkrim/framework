<?php

namespace Illuminate\Concurrency\Console;

use Illuminate\Console\Command;
use ReflectionClass;
use ReflectionParameter;
use ReflectionProperty;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

#[AsCommand(name: 'invoke-serialized-closure')]
class InvokeSerializedClosureCommand extends Command
{
    /**
     * The console command signature.
     *
     * @var string
     */
    protected $signature = 'invoke-serialized-closure {code? : The serialized closure}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Invoke the given serialized closure';

    /**
     * Indicates whether the command should be shown in the Artisan command list.
     *
     * @var bool
     */
    protected $hidden = true;

    /**
     * Execute the console command.
     *
     * @return void
     *
     * @throws \RuntimeException
     */
    public function handle()
    {
        try {
            $this->output->write(json_encode([
                'successful' => true,
                'result' => serialize($this->laravel->call(match (true) {
                    ! is_null($this->argument('code')) => unserialize($this->argument('code')),
                    isset($_SERVER['LARAVEL_INVOKABLE_CLOSURE']) => unserialize(
                        base64_decode($_SERVER['LARAVEL_INVOKABLE_CLOSURE'])
                    ),
                    default => fn () => null,
                })),
            ]));
        } catch (Throwable $e) {
            report($e);

            $this->output->write(json_encode($this->captureException($e)));
        }
    }

    /**
     * Capture the given exception so it can be reconstructed by the parent process.
     */
    protected function captureException(Throwable $e): array
    {
        $reflection = new ReflectionClass($e);
        $constructor = $reflection->getConstructor();

        $parameters = [];
        $reconstructable = true;

        if ($constructor) {
            foreach ($constructor->getParameters() as $parameter) {
                if ($parameter->isVariadic()) {
                    continue;
                }

                $value = $this->captureExceptionParameter($e, $reflection, $parameter);

                if (is_null($value) && ! $parameter->isDefaultValueAvailable()) {
                    $reconstructable = false;
                }

                $parameters[$parameter->name] = $value instanceof Throwable
                    ? $this->captureException($value)
                    : $value;
            }
        }

        return [
            'successful' => false,
            'exception' => $reflection->getName(),
            'message' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'parameters' => $parameters,
            'reconstructable' => $reconstructable,
        ];
    }

    /**
     * Capture the value of the given constructor parameter from the exception instance.
     */
    protected function captureExceptionParameter(Throwable $e, ReflectionClass $reflection, ReflectionParameter $parameter): mixed
    {
        $property = $this->resolveExceptionProperty($reflection, $parameter->name);

        if (is_null($property) || $property->isStatic() || ! $property->isInitialized($e)) {
            return null;
        }

        return $property->getValue($e);
    }

    /**
     * Resolve the property with the given name from the exception's class hierarchy.
     */
    protected function resolveExceptionProperty(ReflectionClass $reflection, string $name): ?ReflectionProperty
    {
        while ($reflection) {
            if ($reflection->hasProperty($name)) {
                return $reflection->getProperty($name);
            }

            $reflection = $reflection->getParentClass();
        }

        return null;
    }
}
