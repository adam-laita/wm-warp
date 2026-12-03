<?php
/**
 * Options of the database part of a migration (More options in the form, build plan 4.3).
 *
 * @package WM\Warp
 */

declare(strict_types=1);

namespace WM\Warp\Database;

/**
 * What to leave out and what the target keeps. Pure logic without WordPress calls.
 *
 * Rows are left out on the source (pull, push, export: they are never read) or, for an import, deleted
 * from the temporary tables before the swap. Both use the same SQL conditions; the conditions name
 * other tables (postmeta refers to posts) through a callback, so they work with temporary tables too.
 */
final class DbOptions {

	public const TRANSIENTS = 'transients';
	public const SPAM       = 'spam';
	public const OEMBED     = 'oembed';
	public const REVISIONS  = 'revisions';
	public const TRASH      = 'trash';

	/**
	 * Logs, statistics and caches (4.13 B): the finished actions of Action Scheduler are left out as rows,
	 * the tables of the catalog are kept by the target (self::$keep).
	 */
	public const LOGS = Catalog::LOGS;

	/**
	 * Row filters in a fixed order.
	 */
	public const FILTERS = array( self::TRANSIENTS, self::SPAM, self::OEMBED, self::REVISIONS, self::TRASH, self::LOGS );

	/**
	 * Filters checked in a new form.
	 */
	public const DEFAULT_FILTERS = array( self::TRANSIENTS, self::SPAM, self::OEMBED );

	/**
	 * Constructor.
	 *
	 * @param string[] $filters      Row filters (self::FILTERS).
	 * @phpstan-param list<string> $filters
	 * @param bool     $guid         Whether find & replace changes the GUID of posts.
	 * @param bool     $keep_plugins Whether the target keeps its list of active plugins.
	 * @param bool     $keep_users   Whether the target keeps its users (users and usermeta are not migrated).
	 * @param bool     $keep_env     Whether the target keeps the settings of its environment (4.13 C).
	 * @param bool     $protect      Whether the target keeps the data of visitors created on it (4.14).
	 * @param string[] $keep         Source tables the target keeps: not migrated, created empty when the
	 *                               target does not have them. Set when the tables are known.
	 * @phpstan-param list<string> $keep
	 */
	public function __construct(
		public readonly array $filters = self::DEFAULT_FILTERS,
		public readonly bool $guid = true,
		public readonly bool $keep_plugins = false,
		public readonly bool $keep_users = false,
		public readonly bool $keep_env = false,
		public readonly bool $protect = false,
		public readonly array $keep = array()
	) {}

	/**
	 * Options from stored or received data; unknown filters are dropped.
	 *
	 * @param array<string, mixed> $data Data from to_array() or the form.
	 */
	public static function from_array( array $data ): self {
		$filters = is_array( $data['filters'] ?? null ) ? $data['filters'] : array();
		$keep    = is_array( $data['keep'] ?? null ) ? array_values( array_filter( $data['keep'], 'is_string' ) ) : array();

		return new self(
			self::clean( $filters ),
			false !== ( $data['guid'] ?? true ),
			true === ( $data['keep_plugins'] ?? false ),
			true === ( $data['keep_users'] ?? false ),
			true === ( $data['keep_env'] ?? false ),
			true === ( $data['protect'] ?? false ),
			$keep
		);
	}

	/**
	 * Known filters in the fixed order.
	 *
	 * @param array<mixed> $filters Filters.
	 * @return list<string>
	 */
	public static function clean( array $filters ): array {
		return array_values( array_intersect( self::FILTERS, $filters ) );
	}

	/**
	 * Data for the state of a run.
	 *
	 * @return array{filters: list<string>, guid: bool, keep_plugins: bool, keep_users: bool, keep_env: bool, protect: bool, keep: list<string>}
	 */
	public function to_array(): array {
		return array(
			'filters'      => $this->filters,
			'guid'         => $this->guid,
			'keep_plugins' => $this->keep_plugins,
			'keep_users'   => $this->keep_users,
			'keep_env'     => $this->keep_env,
			'protect'      => $this->protect,
			'keep'         => $this->keep,
		);
	}

	/**
	 * The same options with the source tables the target keeps.
	 *
	 * @param string[] $keep Source table names.
	 * @phpstan-param list<string> $keep
	 */
	public function with_keep( array $keep ): self {
		return new self( $this->filters, $this->guid, $this->keep_plugins, $this->keep_users, $this->keep_env, $this->protect, $keep );
	}

	/**
	 * The same options without row filters (they are applied on the source).
	 */
	public function without_filters(): self {
		return new self( array(), $this->guid, $this->keep_plugins, $this->keep_users, $this->keep_env, $this->protect, $this->keep );
	}

	/**
	 * Whether the target has to know the options of Warp 0.11 (an older Warp would ignore them silently).
	 */
	public function needs_target_support(): bool {
		return $this->keep_env || $this->protect || array() !== $this->keep;
	}

	/**
	 * Table names without the users of the base prefix when the target keeps its users.
	 *
	 * @param string[] $names  Table names on the source.
	 * @phpstan-param list<string> $names
	 * @param string   $prefix Base table prefix of the source.
	 * @return list<string>
	 */
	public function tables( array $names, string $prefix ): array {
		if ( ! $this->keep_users ) {
			return $names;
		}

		return array_values( array_diff( $names, array( $prefix . 'users', $prefix . 'usermeta' ) ) );
	}

	/**
	 * Source tables of the catalog the target keeps with these options (logs, environment, data of visitors).
	 *
	 * @param string[] $names  Table names on the source.
	 * @phpstan-param list<string> $names
	 * @param string   $prefix Base table prefix of the source.
	 * @return list<string>
	 */
	public function catalog_tables( array $names, string $prefix ): array {
		$kinds = array();
		if ( in_array( self::LOGS, $this->filters, true ) ) {
			$kinds[] = Catalog::LOGS;
		}
		if ( $this->keep_env ) {
			$kinds[] = Catalog::ENV;
		}
		if ( $this->protect ) {
			$kinds[] = Catalog::PROTECT;
		}

		return array() === $kinds ? array() : Catalog::kept_tables( $names, $prefix, $kinds );
	}

	/**
	 * Whether a table is the posts table of a site (base prefix, or a site of a multisite).
	 *
	 * @param string $table  Table name.
	 * @param string $prefix Base table prefix.
	 */
	public static function is_posts( string $table, string $prefix ): bool {
		return 'posts' === self::kind( $table, $prefix )[0];
	}

	/**
	 * SQL conditions a row of the table must meet to be migrated.
	 *
	 * @param string        $table   Table name (on the source).
	 * @param string        $prefix  Base table prefix (on the source).
	 * @param string[]      $filters Row filters.
	 * @phpstan-param list<string> $filters
	 * @param \Closure|null $resolve Real name of a table named by its source name (temporary tables),
	 *                               empty when it is not available; null = the same name.
	 * @phpstan-param (\Closure(string): string)|null $resolve
	 * @return list<string>
	 */
	public static function conditions( string $table, string $prefix, array $filters, ?\Closure $resolve = null ): array {
		[ $kind, $site ] = self::kind( $table, $prefix );

		if ( '' === $kind || array() === $filters ) {
			return array();
		}

		$resolve ??= static fn( string $name ): string => $name;
		$has       = static fn( string $filter ): bool => in_array( $filter, $filters, true );
		$posts     = self::posts_excluded( $filters );
		$result    = array();

		switch ( $kind ) {
			case 'options':
				if ( $has( self::TRANSIENTS ) ) {
					$result[] = "`option_name` NOT LIKE '|_transient|_%' ESCAPE '|'";
					$result[] = "`option_name` NOT LIKE '|_site|_transient|_%' ESCAPE '|'";
				}
				break;

			case 'sitemeta':
				if ( $has( self::TRANSIENTS ) ) {
					$result[] = "`meta_key` NOT LIKE '|_site|_transient|_%' ESCAPE '|'";
				}
				break;

			case 'posts':
				if ( '' !== $posts ) {
					$result[] = 'NOT (' . $posts . ')';
				}
				break;

			case 'postmeta':
				if ( $has( self::OEMBED ) ) {
					$result[] = "`meta_key` NOT LIKE '|_oembed|_%' ESCAPE '|'";
				}
				$related = $resolve( $site . 'posts' );
				if ( '' !== $posts && '' !== $related ) {
					$result[] = '`post_id` NOT IN (SELECT `ID` FROM ' . Db::ident( $related ) . ' WHERE ' . $posts . ')';
				}
				break;

			case 'comments':
				if ( $has( self::SPAM ) ) {
					$result[] = "`comment_approved` <> 'spam'";
				}
				break;

			case 'actionscheduler_actions':
				if ( $has( self::LOGS ) ) {
					$result[] = "`status` NOT IN ('" . implode( "', '", Catalog::DONE_ACTIONS ) . "')";
				}
				break;

			case 'commentmeta':
				$related = $resolve( $site . 'comments' );
				if ( $has( self::SPAM ) && '' !== $related ) {
					$result[] = '`comment_id` NOT IN (SELECT `comment_ID` FROM ' . Db::ident( $related ) . " WHERE `comment_approved` = 'spam')";
				}
				break;
		}

		return $result;
	}

	/**
	 * Tables whose rows are deleted after an import, dependent tables first (postmeta before posts).
	 *
	 * @param string[] $tables  Source table names.
	 * @phpstan-param list<string> $tables
	 * @param string   $prefix  Base table prefix of the source.
	 * @return list<string>
	 */
	public static function delete_order( array $tables, string $prefix ): array {
		$rank = array(
			'postmeta'                => 0,
			'commentmeta'             => 0,
			'options'                 => 1,
			'sitemeta'                => 1,
			'actionscheduler_actions' => 1,
			'posts'                   => 2,
			'comments'                => 2,
		);

		$chosen = array_values( array_filter( $tables, static fn( string $table ): bool => isset( $rank[ self::kind( $table, $prefix )[0] ] ) ) );
		usort( $chosen, static fn( string $a, string $b ): int => $rank[ self::kind( $a, $prefix )[0] ] <=> $rank[ self::kind( $b, $prefix )[0] ] );

		return $chosen;
	}

	/**
	 * Condition matching the posts that are left out, or empty.
	 *
	 * @param string[] $filters Row filters.
	 * @phpstan-param list<string> $filters
	 */
	private static function posts_excluded( array $filters ): string {
		$types = array();
		if ( in_array( self::REVISIONS, $filters, true ) ) {
			$types[] = "'revision'";
		}
		if ( in_array( self::OEMBED, $filters, true ) ) {
			$types[] = "'oembed_cache'";
		}

		$parts = array();
		if ( array() !== $types ) {
			$parts[] = '`post_type` IN (' . implode( ', ', $types ) . ')';
		}
		if ( in_array( self::TRASH, $filters, true ) ) {
			$parts[] = "`post_status` IN ('trash', 'auto-draft')";
		}

		return implode( ' OR ', $parts );
	}

	/**
	 * Kind of a core table and the prefix of its site.
	 *
	 * @param string $table  Table name.
	 * @param string $prefix Base table prefix.
	 * @return array{0: string, 1: string} Kind (options, sitemeta, posts, postmeta, comments, commentmeta,
	 *                                     actionscheduler_actions)
	 *                                     or empty, and the table prefix of the site.
	 */
	private static function kind( string $table, string $prefix ): array {
		if ( $prefix . 'sitemeta' === $table ) {
			return array( 'sitemeta', $prefix );
		}

		if ( 1 === preg_match( '/^' . preg_quote( $prefix, '/' ) . '((?:\d+_)?)(options|posts|postmeta|comments|commentmeta|actionscheduler_actions)$/', $table, $match ) ) {
			return array( $match[2], $prefix . $match[1] );
		}

		return array( '', '' );
	}
}
