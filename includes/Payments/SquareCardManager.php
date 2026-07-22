<?php

namespace Pixeldev\SquareWooSync\Payments;

use Pixeldev\SquareWooSync\Square\SquareHelper;

class SquareCardManager
{
  private $squareHelper;
  private const CACHE_TTL = 5 * MINUTE_IN_SECONDS;
  private const CACHE_PREFIX = 'squaresync_cards_';

  public function __construct(SquareHelper $squareHelper = null)
  {
    $this->squareHelper = $squareHelper ?: new SquareHelper();
  }

  /**
   * List all enabled cards for a user from Square.
   *
   * @param int $user_id WordPress user ID.
   * @return array Array of formatted card data.
   */
  public function list_cards(int $user_id): array
  {
    $cached = get_transient(self::CACHE_PREFIX . $user_id);
    if (false !== $cached) {
      return $cached;
    }

    $square_customer_id = get_user_meta($user_id, 'square_customer_id', true);
    if (empty($square_customer_id)) {
      return [];
    }

    $response = $this->squareHelper->square_api_request(
      '/cards?customer_id=' . urlencode($square_customer_id),
      'GET'
    );

    if (isset($response['error']) || empty($response['data']['cards'])) {
      return [];
    }

    $cards = [];
    foreach ($response['data']['cards'] as $card) {
      if (isset($card['enabled']) && !$card['enabled']) {
        continue;
      }
      $cards[] = $this->format_card_for_display($card);
    }

    set_transient(self::CACHE_PREFIX . $user_id, $cards, self::CACHE_TTL);

    return $cards;
  }

  /**
   * Get a single card from Square.
   *
   * @param string $card_id Square card ID.
   * @return array|null Card data or null if not found.
   */
  public function get_card(string $card_id): ?array
  {
    $response = $this->squareHelper->square_api_request(
      '/cards/' . urlencode($card_id),
      'GET'
    );

    if (isset($response['error']) || empty($response['data']['card'])) {
      return null;
    }

    return $this->format_card_for_display($response['data']['card']);
  }

  /**
   * Disable (soft-delete) a card on Square.
   *
   * @param string $card_id Square card ID.
   * @param int    $user_id WordPress user ID (for cache invalidation).
   * @return bool True on success.
   */
  public function disable_card(string $card_id, int $user_id): bool
  {
    $response = $this->squareHelper->square_api_request(
      '/cards/' . urlencode($card_id) . '/disable',
      'POST'
    );

    if (isset($response['error'])) {
      return false;
    }

    $this->invalidate_cache($user_id);
    return true;
  }

  /**
   * Invalidate the card cache for a user.
   *
   * @param int $user_id WordPress user ID.
   */
  public function invalidate_cache(int $user_id): void
  {
    delete_transient(self::CACHE_PREFIX . $user_id);
  }

  /**
   * Normalize Square card data into a display-friendly format.
   *
   * @param array $card Raw Square card object.
   * @return array Formatted card data.
   */
  public function format_card_for_display(array $card): array
  {
    return [
      'id'        => $card['id'] ?? '',
      'brand'     => strtolower($card['card_brand'] ?? ''),
      'last4'     => $card['last_4'] ?? '',
      'exp_month' => $card['exp_month'] ?? '',
      'exp_year'  => $card['exp_year'] ?? '',
    ];
  }
}
