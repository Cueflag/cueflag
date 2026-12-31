<?php
namespace Cueflag\Tests;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Cueflag\Mux\Credentials;

/**
 * A fake transient store and fake credentials, so Mux\Client::cached() answers from a cache a
 * test fills (put_mux()), and records the background lookups it schedules. No network, and the
 * secret is a fake.
 */
trait FakeMuxCache {
	/** @var array<string, mixed> */
	private array $mux_transients = array();
	/** @var list<array{0: string, 1: array}> */
	private array $mux_scheduled = array();
	private ?Credentials $mux_credentials = null;

	private function fake_mux_cache(): void {
		$this->mux_transients = array();
		$this->mux_scheduled  = array();
		Credentials::reset();
		$this->mux_credentials = new Credentials( 'cueflagfaketoken01', 'fakeSecret+for/cueflag=tests0123456789' );
		// Whatever the test holds now: set $this->mux_credentials to null (and Credentials::reset())
		// for a site without the API.
		Filters\expectApplied( 'cueflag_mux_credentials' )->andReturnUsing( fn() => $this->mux_credentials );
		Functions\when( 'get_transient' )->alias( fn( $k ) => $this->mux_transients[ $k ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v ) {
				$this->mux_transients[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'wp_next_scheduled' )->alias(
			fn( $hook, $args = array() ) => in_array( array( $hook, $args ), $this->mux_scheduled, true ) ? time() + 1 : false
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $ts, $hook, $args = array() ) {
				$this->mux_scheduled[] = array( $hook, $args );
				return true;
			}
		);
	}

	/** What the cache holds for a playback ID (as lookup() would have stored it). */
	private function put_mux( string $id, array $over = array() ): void {
		$env  = $this->mux_credentials->environment();
		$data = $over + array( 'policy' => 'signed', 'type' => 'asset', 'asset_id' => 'As00xyz', 'duration_ds' => 6000, 'title' => 'T', 'status' => 'ready' );
		$this->mux_transients[ 'cueflag_mux_' . $env . '_' . $id ] = array( 'id' => $id, 'data' => $data );
	}

	/** A cached failure for a playback ID ("not_found", "unauthorized"…). */
	private function put_mux_error( string $id, string $code ): void {
		$this->mux_transients[ 'cueflag_mux_' . $this->mux_credentials->environment() . '_' . $id ] = array( 'id' => $id, 'error' => $code );
	}
}
