<?php

namespace App\Services\Policy;

use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\Node;
use Throwable;

/**
 * F2 formula engine: arithmetic over whitelisted numeric variables with ROUND / ROUND_TO / MIN / MAX / IF.
 * Built on symfony/expression-language, never eval. Only plain numbers, the listed variables, arithmetic,
 * comparison, and/or/not, the ternary and the five functions are allowed: no attribute or method access, no
 * arrays, no regex, no constant()/enum(). A policy of value_type 'formula' holds the expression (string);
 * an empty value means "no formula", and the caller keeps its built-in calculation.
 */
class FormulaEngine
{
    /** The variables each formula policy may use. A formula policy must be listed here. */
    public const VARIABLES = [
        'payroll.ot_pay_formula' => ['hourly_rate', 'hours', 'multiplier', 'basic', 'days_in_period', 'hours_per_day'],
        'payroll.pension_employee_formula' => ['earned', 'basic', 'rate'],
        // A json map {"<leave category id>": "<formula>"}: each formula is checked on its own.
        'leave.accrual_formulas' => ['allocated_days', 'months_worked', 'months_this_year', 'days_worked', 'service_years'],
    ];

    /** Formula policies whose value is a map of formulas (one per leave category, …) rather than one string. */
    public const MAP_KEYS = ['leave.accrual_formulas'];

    private const BINARY_OPS = ['+', '-', '*', '/', '%', '**', '<', '>', '<=', '>=', '==', '!=', 'and', 'or', '&&', '||'];

    private static ?ExpressionLanguage $language = null;

    /** Evaluate $expression with $vars (only their names are allowed). Throws InvalidArgumentException on a bad formula. */
    public static function evaluate(string $expression, array $vars): float
    {
        $names = array_keys($vars);
        $error = self::validate($expression, $names);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }
        try {
            $result = self::language()->evaluate($expression, array_map(fn ($v) => is_bool($v) ? $v : (float) $v, $vars));
        } catch (Throwable $e) {
            throw new InvalidArgumentException('Formula could not be calculated: ' . $e->getMessage());
        }
        if (!is_numeric($result) && !is_bool($result)) {
            throw new InvalidArgumentException('Formula did not produce a number.');
        }
        $result = (float) $result;
        if (is_nan($result) || is_infinite($result)) {
            throw new InvalidArgumentException('Formula produced an invalid number (division by zero?).');
        }
        return $result;
    }

    /** For admin input: null when $expression is a valid formula over $allowedNames, otherwise a readable message. */
    public static function validate(string $expression, array $allowedNames): ?string
    {
        if (trim($expression) === '' || strlen($expression) > 500) {
            return 'Formula must be between 1 and 500 characters.';
        }
        try {
            $parsed = self::language()->parse($expression, array_values($allowedNames));
        } catch (Throwable $e) {
            return 'Invalid formula: ' . $e->getMessage() . ' Allowed variables: ' . implode(', ', $allowedNames) . '.';
        }
        return self::checkNode($parsed->getNodes());
    }

    /** Throws InvalidArgumentException when $value is not a valid stored value for formula policy $key (PolicyValue::saving). */
    public static function assertValidPolicyValue(string $key, $value): void
    {
        if (!array_key_exists($key, self::VARIABLES) || $value === null || $value === '' || $value === []) {
            return;
        }
        $formulas = in_array($key, self::MAP_KEYS, true) ? $value : [$value];
        if (!is_array($formulas)) {
            throw new InvalidArgumentException("Policy [{$key}] must be a map of formulas.");
        }
        foreach ($formulas as $formula) {
            $error = is_string($formula) ? self::validate($formula, self::VARIABLES[$key]) : 'Formula must be text.';
            if ($error !== null) {
                throw new InvalidArgumentException("Policy [{$key}]: {$error}");
            }
        }
    }

    /**
     * Resolve formula policy $key (PolicyResolver layers apply) and evaluate it. Returns null when the policy is
     * empty, so the caller uses its built-in calculation; a broken stored formula is logged and also returns null
     * (payroll must never stop on a bad admin entry — the built-in figure is today's behaviour).
     */
    public static function policy(string $key, array $vars, $employee = null, $date = null, ?int $resortId = null, ?string $mapKey = null): ?float
    {
        $expression = PolicyResolver::get($key, $employee, $date, $resortId);
        if ($mapKey !== null) {
            $expression = is_array($expression) ? ($expression[$mapKey] ?? null) : null;
        }
        if (!is_string($expression) || trim($expression) === '') {
            return null;
        }
        $allowed = self::VARIABLES[$key] ?? [];
        try {
            return self::evaluate($expression, array_intersect_key($vars, array_flip($allowed)) + array_fill_keys($allowed, 0));
        } catch (InvalidArgumentException $e) {
            Log::warning("Formula policy [{$key}] ignored: " . $e->getMessage());
            return null;
        }
    }

    private static function checkNode(Node\Node $node): ?string
    {
        $ok = match (true) {
            $node instanceof Node\ArgumentsNode => true,
            $node instanceof Node\ArrayNode, $node instanceof Node\GetAttrNode => false,
            $node instanceof Node\ConstantNode => is_int($node->attributes['value']) || is_float($node->attributes['value'])
                || is_bool($node->attributes['value']) || $node->attributes['value'] === null,
            $node instanceof Node\BinaryNode => in_array($node->attributes['operator'], self::BINARY_OPS, true),
            $node instanceof Node\UnaryNode, $node instanceof Node\ConditionalNode, $node instanceof Node\NameNode,
            $node instanceof Node\FunctionNode => true,
            $node::class === Node\Node::class => true,
            default => false,
        };
        if (!$ok) {
            return 'Formula uses something that is not allowed (only numbers, variables, + - * / % **, comparisons, and/or/not, ?:, ROUND, ROUND_TO, MIN, MAX, IF).';
        }
        foreach ($node->nodes as $child) {
            if ($child instanceof Node\Node && ($error = self::checkNode($child)) !== null) {
                return $error;
            }
        }
        return null;
    }

    private static function language(): ExpressionLanguage
    {
        if (self::$language) {
            return self::$language;
        }
        // Subclass without the built-in constant()/enum()/min()/max()/count(): only the functions below exist.
        $language = new class extends ExpressionLanguage {
            protected function registerFunctions(): void
            {
            }
        };
        $noCompile = fn () => throw new \LogicException('Formulas are evaluated, not compiled.');
        $num = fn ($v) => is_bool($v) ? (int) $v : (float) $v;
        $language->addFunction(new ExpressionFunction('ROUND', $noCompile, fn ($a, $x, $dp = 0) => round($num($x), (int) $dp)));
        // Currency rounding: ROUND_TO(x, 0.05) rounds to the nearest 0.05 (half up); ROUND_TO(x, 1) to whole units.
        $language->addFunction(new ExpressionFunction('ROUND_TO', $noCompile,
            fn ($a, $x, $step = 0.01) => (float) $step > 0 ? round(round($num($x) / (float) $step) * (float) $step, 6) : $num($x)));
        $language->addFunction(new ExpressionFunction('MIN', $noCompile, fn ($a, ...$xs) => min(array_map($num, $xs ?: [0]))));
        $language->addFunction(new ExpressionFunction('MAX', $noCompile, fn ($a, ...$xs) => max(array_map($num, $xs ?: [0]))));
        $language->addFunction(new ExpressionFunction('IF', $noCompile, fn ($a, $cond, $then, $else = 0) => $cond ? $then : $else));
        return self::$language = $language;
    }
}
