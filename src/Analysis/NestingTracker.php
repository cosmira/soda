<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

/** Owns nesting depth for each active callable; anonymous scopes are suspended. */
final class NestingTracker
{
    /**
     * Maximum nesting depth recorded for each named callable.
     *
     * @var array<string, array{depth: int, line: int}>
     */
    private array $nestingByMethod = [];

    /**
     * Saved callable names and depths restored when leaving nested scopes.
     *
     * @var list<array{name: string|null, depth: int}>
     */
    private array $scopes = [];

    /**
     * Callable whose control structures are currently being counted.
     */
    private ?string $name = null;

    /**
     * Nesting depth reached inside the callable being tracked.
     */
    private int $depth = 0;

    /**
     * Start method using the current analysis state.
     */
    public function startMethod(string $name, int $line): void
    {
        $this->enterClosure();
        $this->name = $name;
        $this->nestingByMethod[$name] = ['depth' => 0, 'line' => $line];
    }

    /**
     * Restore the depth saved on entry to this callable.
     */
    public function endMethod(): void
    {
        $previous = array_pop($this->scopes) ?? throw new \LogicException('Cannot close a callable without an active scope.');
        $this->name = $previous['name'];
        $this->depth = $previous['depth'];
    }

    /**
     * Suspend named-callable accounting while traversing an anonymous scope.
     */
    public function enterClosure(): void
    {
        $this->scopes[] = ['name' => $this->name, 'depth' => $this->depth];
        $this->name = null;
        $this->depth = 0;
    }

    /**
     * Resume the enclosing scope after an anonymous callable.
     */
    public function leaveClosure(): void
    {
        $this->endMethod();
    }

    /**
     * Push control using the current analysis state.
     */
    public function pushControl(int $line): void
    {
        $this->depth++;
        if ($this->name === null) {
            return;
        }

        $maximum = $this->nestingByMethod[$this->name];
        if ($this->depth > $maximum['depth']) {
            $this->nestingByMethod[$this->name] = ['depth' => $this->depth, 'line' => $line];
        }
    }

    /**
     * A control structure must close in the scope that opened it.
     */
    public function popControl(): void
    {
        throw_if($this->depth === 0, \LogicException::class, 'Cannot close a control structure at depth zero.');

        $this->depth--;
    }

    /**
     * Return the maximum control-flow nesting depth for each named callable.
     *
     * @return array<string, array{depth: int, line: int}>
     */
    public function nestingByMethod(): array
    {
        return $this->nestingByMethod;
    }
}
