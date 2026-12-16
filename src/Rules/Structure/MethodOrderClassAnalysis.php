<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure;

/**
 * @internal
 */
final readonly class MethodOrderClassAnalysis
{
    /**
     * Declaration indexes distinguish methods written on the same line.
     *
     * @var array<string, int>
     */
    private array $positions;

    /**
     * Adjacent calls inside a repeated sequence cannot impose a declaration order.
     *
     * @var array<string, true>
     */
    private array $cycles;

    /**
     * Retain declared method order and call relationships for one class.
     *
     * @param list<MethodOrderMethod> $methods
     * @param string                  $name    Original declaration name retained for diagnostics.
     */
    public function __construct(
        /**
         * Original class declaration name retained for ordering diagnostics.
         */
        public string $name,
        /**
         * Methods in declaration order with their recorded call sequences.
         */
        public array $methods,
    ) {
        $this->positions = array_flip(array_column($methods, 'normalizedName'));
        $this->cycles = $this->cyclicEdges();
    }

    /**
     * Check a call-order constraint, ignoring contradictory edges within cycles.
     */
    public function isOutOfOrder(?string $first, string $second): bool
    {
        if ($first === null || array_key_exists($first.'>'.$second, $this->cycles)) {
            return false;
        }

        return $this->position($first) > $this->position($second);
    }

    /**
     * The scanner only emits calls to declared private helpers.
     */
    private function position(string $name): int
    {
        return $this->positions[$name] ?? throw new \LogicException("Unknown helper {$name} in {$this->name}.");
    }

    /**
     * Each helper belongs to one caller. A repeated target closes a cycle
     * across every intervening edge, including overlapping repetitions.
     *
     * @return array<string, true>
     */
    private function cyclicEdges(): array
    {
        $cyclic = [];
        foreach ($this->methods as $caller) {
            $last = array_flip($caller->calls);
            if (count($last) === count($caller->calls)) {
                continue;
            }

            $end = -1;
            $previous = null;
            foreach ($caller->calls as $index => $call) {
                if ($previous !== null && $index <= $end) {
                    $cyclic[$previous.'>'.$call] = true;
                }

                $end = max($end, $last[$call]);
                $previous = $call;
            }
        }

        return $cyclic;
    }

    /**
     * Index methods by normalized name while preserving declaration order.
     *
     * @return array<string, MethodOrderMethod>
     */
    public function methodsByName(): array
    {
        return array_column($this->methods, null, 'normalizedName');
    }
}
