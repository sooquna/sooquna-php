<?php

declare(strict_types=1);

namespace Sooquna;

/** What a rule or a screen answers with. */
final class Action
{
    /** Stop it, and say why. @return array<string, mixed> */
    public static function block(string $message): array
    {
        return ['type' => 'block', 'message' => $message];
    }

    /** Tell the cashier something; the sale goes on. @return array<string, mixed> */
    public static function notice(string $message): array
    {
        return ['type' => 'notice', 'message' => $message];
    }

    /** Add a line to the sale. $price is like "12.50" in the store's currency. @return array<string, mixed> */
    public static function addLine(string $title, string $price, int $quantity = 1, bool $taxable = false): array
    {
        return ['type' => 'add_line', 'title' => $title, 'price' => $price, 'quantity' => $quantity, 'taxable' => $taxable];
    }

    /** Show a short message (screens). @return array<string, mixed> */
    public static function toast(string $message): array
    {
        return ['type' => 'toast', 'message' => $message];
    }

    /** Put a discount code on the sale (the pos.ticket screen). @return array<string, mixed> */
    public static function applyCode(string $code): array
    {
        return ['type' => 'apply_code', 'code' => $code];
    }

    /** Close the screen. @return array<string, mixed> */
    public static function close(): array
    {
        return ['type' => 'close'];
    }

    /** Load the page behind the screen again. @return array<string, mixed> */
    public static function refresh(): array
    {
        return ['type' => 'refresh'];
    }
}
