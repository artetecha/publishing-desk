<?php
/**
 * The single OAuth scope. WordPress capabilities still decide what each tool may do.
 *
 * @package PublishingDesk
 */

declare( strict_types=1 );

namespace PublishingDesk\OAuth;

defined( 'ABSPATH' ) || exit;

final class Scope {

	/**
	 * Parses a space-separated scope string. "" means the default scope.
	 *
	 * @return string[]|null The scopes, or null if any is unknown.
	 */
	public static function parse( string $scope ): ?array {
		$scopes = preg_split( '/\s+/', trim( $scope ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $scopes ) {
			return array( Urls::SCOPE );
		}
		foreach ( $scopes as $value ) {
			if ( Urls::SCOPE !== $value ) {
				return null;
			}
		}
		return array_values( array_unique( $scopes ) );
	}

	public static function valid( string $scope ): bool {
		return null !== self::parse( $scope );
	}

	/** Whether every scope in $requested is also in $granted (a client may narrow, never widen). */
	public static function within( array $requested, string $granted ): bool {
		$have = preg_split( '/\s+/', trim( $granted ), -1, PREG_SPLIT_NO_EMPTY );
		return ! array_diff( $requested, $have );
	}
}
