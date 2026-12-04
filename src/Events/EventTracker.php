<?php

declare(strict_types=1);

namespace Ranetrace\Laravel\Events;

use InvalidArgumentException;
use Ranetrace\Laravel\Facades\Ranetrace;

/**
 * Stateless helper for composing and dispatching tracked events. Methods are
 * static by design: the class holds no state and ultimately delegates to
 * `Ranetrace::trackEvent()`. The `RanetraceEvents` facade fronts it for a
 * consistent `Ranetrace*`-prefixed API surface (the facade resolves the
 * container instance and PHP dispatches the static methods on it).
 */
class EventTracker
{
    // Standard event name constants to prevent typos and ensure consistency
    public const string PRODUCT_ADDED_TO_CART = 'product_added_to_cart';

    public const string PRODUCT_REMOVED_FROM_CART = 'product_removed_from_cart';

    public const string CART_VIEWED = 'cart_viewed';

    public const string CHECKOUT_STARTED = 'checkout_started';

    public const string CHECKOUT_COMPLETED = 'checkout_completed';

    public const string SALE = 'sale';

    public const string USER_REGISTERED = 'user_registered';

    public const string USER_LOGGED_IN = 'user_logged_in';

    public const string USER_LOGGED_OUT = 'user_logged_out';

    public const string PAGE_VIEW = 'page_view';

    public const string SEARCH = 'search';

    public const string NEWSLETTER_SIGNUP = 'newsletter_signup';

    public const string CONTACT_FORM_SUBMITTED = 'contact_form_submitted';

    /**
     * Validate an event name to ensure it follows naming conventions
     *
     * Valid event names:
     * - snake_case format (lowercase with underscores)
     * - 3-50 characters long
     * - Start with a letter
     * - Only contain letters, numbers, and underscores
     */
    public static function validateEventName(string $eventName): bool
    {
        // Check length
        if (mb_strlen($eventName, encoding: 'UTF-8') < 3 || mb_strlen($eventName, encoding: 'UTF-8') > 50) {
            return false;
        }

        // Check format: snake_case, starts with letter, only letters/numbers/underscores
        return preg_match('/^[a-z][a-z0-9_]*$/', $eventName) === 1;
    }

    /**
     * Throw exception if event name is invalid
     */
    public static function ensureValidEventName(string $eventName): void
    {
        if (! self::validateEventName($eventName)) {
            throw new InvalidArgumentException(
                "Invalid event name '{$eventName}'. Event names must be 3-50 characters, ".
                'use snake_case format (lowercase with underscores), start with a letter, '.
                'and only contain letters, numbers, and underscores.'
            );
        }
    }

    /**
     * Track a product being added to cart
     */
    public static function productAddedToCart(
        string $productId,
        string $productName,
        float $price,
        int $quantity = 1,
        ?string $category = null,
        array $additionalProperties = []
    ): void {
        $properties = array_merge([
            'product_id' => $productId,
            'product_name' => $productName,
            'price' => $price,
            'quantity' => $quantity,
            'total_value' => $price * $quantity,
        ], $additionalProperties);

        if ($category) {
            $properties['category'] = $category;
        }

        Ranetrace::trackEvent(self::PRODUCT_ADDED_TO_CART, $properties);
    }

    /**
     * Track a sale/purchase
     */
    public static function sale(
        string $orderId,
        float $totalAmount,
        array $products = [],
        ?string $currency = 'USD',
        array $additionalProperties = []
    ): void {
        $properties = array_merge([
            'order_id' => $orderId,
            'total_amount' => $totalAmount,
            'currency' => $currency,
            'products' => $products,
            'product_count' => count($products),
        ], $additionalProperties);

        Ranetrace::trackEvent(self::SALE, $properties);
    }

    /**
     * Track user registration
     */
    public static function userRegistered(int|string|null $userId = null, array $additionalProperties = []): void
    {
        Ranetrace::trackEvent(self::USER_REGISTERED, $additionalProperties, $userId);
    }

    /**
     * Track user login
     */
    public static function userLoggedIn(int|string|null $userId = null, array $additionalProperties = []): void
    {
        Ranetrace::trackEvent(self::USER_LOGGED_IN, $additionalProperties, $userId);
    }

    /**
     * Track page view (different from analytics, this is for specific tracked pages)
     */
    public static function pageView(string $pageName, array $additionalProperties = []): void
    {
        $properties = array_merge([
            'page_name' => $pageName,
        ], $additionalProperties);

        Ranetrace::trackEvent(self::PAGE_VIEW, $properties);
    }

    /**
     * Track custom event with custom properties
     * This method validates the event name to ensure consistency
     */
    public static function custom(string $eventName, array $properties = [], int|string|null $userId = null): void
    {
        self::ensureValidEventName($eventName);
        Ranetrace::trackEvent($eventName, $properties, $userId);
    }

    /**
     * Track custom event without validation (for advanced users who need flexibility)
     * Use this only if you need to bypass validation for specific cases
     */
    public static function customUnsafe(string $eventName, array $properties = [], int|string|null $userId = null): void
    {
        Ranetrace::trackEvent($eventName, $properties, $userId, false);
    }
}
