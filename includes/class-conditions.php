<?php
/**
 * Conditional logic evaluator. Mirrors assets/js/form.js exactly.
 *
 * Shape:
 * {
 *   "action": "show" | "hide",          // only used for field visibility
 *   "logic":  "all" | "any",
 *   "rules":  [ { "field": "budget", "op": "gt", "value": "5000" },
 *               { "logic": "any", "rules": [ ... ] } ]   // nested group
 * }
 *
 * @package CrizForms
 */

namespace CrizForms;

defined( 'ABSPATH' ) || exit;

final class Conditions {

	const OPERATORS = array( 'is', 'is_not', 'contains', 'not_contains', 'starts_with', 'ends_with', 'gt', 'lt', 'empty', 'not_empty' );
	const MAX_DEPTH = 3;

	/**
	 * Does a condition group match the values? A missing or empty group always matches.
	 *
	 * @param array|null $group  Condition group.
	 * @param array      $values Field values keyed by field name.
	 * @return bool
	 */
	public static function matches( $group, array $values ) {
		if ( empty( $group ) || empty( $group['rules'] ) ) {
			return true;
		}
		return self::eval_group( $group, $values, 0 );
	}

	/**
	 * Is a field visible given current values?
	 *
	 * @param array $field  Field config.
	 * @param array $values Values.
	 * @return bool
	 */
	public static function field_visible( array $field, array $values ) {
		$cond = isset( $field['conditions'] ) ? $field['conditions'] : null;
		if ( empty( $cond ) || empty( $cond['rules'] ) ) {
			return true;
		}
		$result = self::eval_group( $cond, $values, 0 );
		return ( isset( $cond['action'] ) && 'hide' === $cond['action'] ) ? ! $result : $result;
	}

	/**
	 * Resolve visibility for every field, in order. Hidden fields count as empty
	 * for later rules, so chains of conditions behave like the browser.
	 *
	 * @param array $fields Field configs.
	 * @param array $values Values.
	 * @return array<string,bool> name => visible
	 */
	public static function visibility( array $fields, array $values ) {
		$visible = array();
		$current = $values;
		foreach ( $fields as $field ) {
			$name             = $field['name'];
			$is_visible       = self::field_visible( $field, $current );
			$visible[ $name ] = $is_visible;
			if ( ! $is_visible ) {
				$current[ $name ] = '';
			}
		}
		return $visible;
	}

	/**
	 * Evaluate a group.
	 *
	 * @param array $group  Group.
	 * @param array $values Values.
	 * @param int   $depth  Depth.
	 * @return bool
	 */
	private static function eval_group( array $group, array $values, $depth ) {
		$logic = ( isset( $group['logic'] ) && 'any' === $group['logic'] ) ? 'any' : 'all';
		$rules = isset( $group['rules'] ) && is_array( $group['rules'] ) ? $group['rules'] : array();
		if ( ! $rules ) {
			return true;
		}
		foreach ( $rules as $rule ) {
			$result = ( isset( $rule['rules'] ) && $depth < self::MAX_DEPTH )
				? self::eval_group( $rule, $values, $depth + 1 )
				: self::eval_rule( $rule, $values );
			if ( 'any' === $logic && $result ) {
				return true;
			}
			if ( 'all' === $logic && ! $result ) {
				return false;
			}
		}
		return 'all' === $logic;
	}

	/**
	 * Evaluate one rule.
	 *
	 * @param array $rule   Rule.
	 * @param array $values Values.
	 * @return bool
	 */
	private static function eval_rule( array $rule, array $values ) {
		$field  = isset( $rule['field'] ) ? (string) $rule['field'] : '';
		$op     = isset( $rule['op'] ) ? (string) $rule['op'] : 'is';
		$target = isset( $rule['value'] ) ? strtolower( trim( (string) $rule['value'] ) ) : '';
		$actual = isset( $values[ $field ] ) ? $values[ $field ] : '';
		$list   = array_map(
			function ( $v ) {
				return strtolower( trim( (string) $v ) );
			},
			is_array( $actual ) ? array_values( $actual ) : array( $actual )
		);
		$list   = array_values( array_filter( $list, 'strlen' ) );
		$joined = implode( ', ', $list );

		switch ( $op ) {
			case 'empty':
				return ! $list;
			case 'not_empty':
				return (bool) $list;
			case 'is':
				return in_array( $target, $list, true ) || ( ! $list && '' === $target );
			case 'is_not':
				return ! in_array( $target, $list, true );
			case 'contains':
				return '' !== $target && false !== strpos( $joined, $target );
			case 'not_contains':
				return '' === $target || false === strpos( $joined, $target );
			case 'starts_with':
				return '' !== $target && 0 === strpos( $joined, $target );
			case 'ends_with':
				return '' !== $target && substr( $joined, -strlen( $target ) ) === $target;
			case 'gt':
				return is_numeric( $joined ) && is_numeric( $target ) && (float) $joined > (float) $target;
			case 'lt':
				return is_numeric( $joined ) && is_numeric( $target ) && (float) $joined < (float) $target;
		}
		return false;
	}

	/**
	 * Sanitize a condition group from admin input.
	 *
	 * @param mixed $group Raw group.
	 * @param bool  $with_action Include show/hide action.
	 * @param int   $depth Depth.
	 * @return array|null
	 */
	public static function sanitize( $group, $with_action = true, $depth = 0 ) {
		if ( ! is_array( $group ) || empty( $group['rules'] ) || ! is_array( $group['rules'] ) ) {
			return null;
		}
		$out = array(
			'logic' => ( isset( $group['logic'] ) && 'any' === $group['logic'] ) ? 'any' : 'all',
			'rules' => array(),
		);
		if ( $with_action ) {
			$out['action'] = ( isset( $group['action'] ) && 'hide' === $group['action'] ) ? 'hide' : 'show';
		}
		foreach ( $group['rules'] as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			if ( isset( $rule['rules'] ) ) {
				if ( $depth + 1 < self::MAX_DEPTH ) {
					$nested = self::sanitize( $rule, false, $depth + 1 );
					if ( $nested ) {
						$out['rules'][] = $nested;
					}
				}
				continue;
			}
			$op = isset( $rule['op'] ) && in_array( $rule['op'], self::OPERATORS, true ) ? $rule['op'] : 'is';
			$out['rules'][] = array(
				'field' => isset( $rule['field'] ) ? sanitize_key( $rule['field'] ) : '',
				'op'    => $op,
				'value' => isset( $rule['value'] ) ? sanitize_text_field( (string) $rule['value'] ) : '',
			);
		}
		return $out['rules'] ? $out : null;
	}
}
