<?php
/**
 * Times block rendering for each block type.
 *
 * @package LifecycleProfiler
 */

namespace LifecycleProfiler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Times each block render, and adds the times up by block type.
 *
 * WordPress fires pre_render_block before it renders a block, and render_block
 * after. Both fire for top-level and inner blocks. A block's total time
 * includes its inner blocks. Its self time leaves them out.
 *
 * A block type can nest inside itself, such as a group inside a group. Only
 * the outer block adds to the total time of its type, so the time of the inner
 * block is not counted twice.
 *
 * Blocks without a name are skipped. They are mostly the empty space between
 * blocks.
 *
 * Some blocks call WP_Block::render() again on themselves, without
 * pre_render_block. For example, core/comment-template renders itself once
 * for each comment. Each of those renders still fires render_block. So the
 * timer tracks every running render, and only the render that follows
 * pre_render_block stops the timer of its block.
 */
final class Block_Timer {

	/**
	 * Report section for block times.
	 */
	const SECTION = 'blocks';

	/**
	 * Blocks that started but did not end yet, innermost last.
	 *
	 * @var array<int, array{name: string, start: float, inner_time: float}>
	 */
	private $open = array();

	/**
	 * Calls, total time and self time of each block type, by name.
	 *
	 * @var array<string, array{name: string, calls: int, total_time: float, self_time: float}>
	 */
	private $blocks = array();

	/**
	 * Number of open blocks of each type, by name.
	 *
	 * @var array<string, int>
	 */
	private $depth = array();

	/**
	 * Whether the next WP_Block::render() call renders a block that start() opened.
	 *
	 * @var bool
	 */
	private $pending = false;

	/**
	 * Running WP_Block::render() calls, innermost last. True if the render
	 * belongs to a block that start() opened.
	 *
	 * @var bool[]
	 */
	private $renders = array();

	/**
	 * Adds the hooks. Call this from the mu-plugin loader.
	 */
	public function register(): void {
		// Last, so the timer sees whether another filter returned content.
		add_filter( 'pre_render_block', array( $this, 'start' ), PHP_INT_MAX, 2 );
		// WP_Block::render() applies this filter first, and nothing else in core applies it.
		add_filter( 'interactivity_process_directives', array( $this, 'enter_render' ), PHP_INT_MIN );
		// Last, so the time includes the other render_block filters.
		add_filter( 'render_block', array( $this, 'stop' ), PHP_INT_MAX, 2 );

		// Before the report is saved at PHP_INT_MAX.
		add_action( 'shutdown', array( $this, 'record_blocks' ), PHP_INT_MAX - 10, 0 );
		add_action( 'lifecycle_profiler_stop', array( $this, 'unregister' ) );
	}

	/**
	 * Removes the hooks.
	 */
	public function unregister(): void {
		remove_filter( 'pre_render_block', array( $this, 'start' ), PHP_INT_MAX );
		remove_filter( 'interactivity_process_directives', array( $this, 'enter_render' ), PHP_INT_MIN );
		remove_filter( 'render_block', array( $this, 'stop' ), PHP_INT_MAX );
		remove_action( 'shutdown', array( $this, 'record_blocks' ), PHP_INT_MAX - 10 );
	}

	/**
	 * Starts timing a block.
	 *
	 * If an earlier filter returned content, WordPress does not render the
	 * block and does not fire render_block, so the timer does not start.
	 *
	 * @param string|null          $pre          Content from an earlier filter, or null to render the block.
	 * @param array<string, mixed> $parsed_block Parsed block.
	 * @return string|null The same value.
	 */
	public function start( $pre, $parsed_block ) {
		$raw_start = microtime( true );

		try {
			$name = $this->get_block_name( $parsed_block );

			$this->pending = null === $pre && null !== $name;

			if ( $this->pending ) {
				$this->open[] = array(
					'name'       => $name,
					'start'      => Clock::now(),
					'inner_time' => 0.0,
				);

				$this->depth[ $name ] = ( $this->depth[ $name ] ?? 0 ) + 1;
			}

			return $pre;
		} finally {
			Clock::add_overhead_since( $raw_start );
		}
	}

	/**
	 * Notes that WP_Block::render() started.
	 *
	 * @param mixed $enabled Filter value, passed through unchanged.
	 * @return mixed The same value.
	 */
	public function enter_render( $enabled ) {
		$this->renders[] = $this->pending;
		$this->pending   = false;

		return $enabled;
	}

	/**
	 * Stops timing a block and adds its time to its block type.
	 *
	 * Does nothing for a render that did not follow pre_render_block, such as
	 * a block that renders itself again. Also does nothing if the innermost
	 * open block has another name.
	 *
	 * @param string               $content Rendered block content.
	 * @param array<string, mixed> $block   Parsed block.
	 * @return string The same content.
	 */
	public function stop( $content, $block ) {
		$raw_start = microtime( true );

		try {
			// Null if a render started before the timer was registered.
			$opened = array_pop( $this->renders );

			if ( true !== $opened ) {
				return $content;
			}

			$name = $this->get_block_name( $block );
			$last = end( $this->open );

			if ( null === $name || false === $last || $last['name'] !== $name ) {
				return $content;
			}

			array_pop( $this->open );
			--$this->depth[ $name ];

			$total = Clock::now() - $last['start'];

			if ( array() !== $this->open ) {
				$this->open[ count( $this->open ) - 1 ]['inner_time'] += $total;
			}

			if ( ! isset( $this->blocks[ $name ] ) ) {
				$this->blocks[ $name ] = array(
					'name'       => $name,
					'calls'      => 0,
					'total_time' => 0.0,
					'self_time'  => 0.0,
				);
			}

			++$this->blocks[ $name ]['calls'];
			$this->blocks[ $name ]['self_time'] += $total - $last['inner_time'];

			if ( 0 === $this->depth[ $name ] ) {
				$this->blocks[ $name ]['total_time'] += $total;
			}

			return $content;
		} finally {
			Clock::add_overhead_since( $raw_start );
		}
	}

	/**
	 * Adds each block type to the report.
	 */
	public function record_blocks(): void {
		$raw_start = microtime( true );

		try {
			foreach ( $this->blocks as $name => $block ) {
				$block['total_time'] = seconds_to_ms( $block['total_time'] );
				$block['self_time']  = seconds_to_ms( $block['self_time'] );

				add_report_entry( self::SECTION, $name, $block );
			}
		} finally {
			Clock::add_overhead_since( $raw_start );
		}
	}

	/**
	 * Returns the name of a parsed block.
	 *
	 * @param mixed $block Parsed block.
	 * @return string|null Block name, such as "core/paragraph", or null if it has none.
	 */
	private function get_block_name( $block ): ?string {
		if ( ! is_array( $block ) || ! isset( $block['blockName'] ) || ! is_string( $block['blockName'] ) ) {
			return null;
		}

		return $block['blockName'];
	}
}
