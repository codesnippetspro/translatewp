<?php

namespace TranslateWP\Components;

/** Where the translated page addresses are kept. */
interface AddressStore {

	/** The row of a translated path in a language, null when there is none. */
	public function find( string $locale, string $path_hash ): ?array;

	/** Every row of one object in one language, oldest first. */
	public function for_object( int $object_id, string $locale ): array;

	/** Every active row of one object, whatever the language. */
	public function active_for_object( int $object_id ): array;

	/** Every active row of the given objects, whatever the language. */
	public function active_for_objects( array $object_ids ): array;

	/** The rows of the given path hashes in one language, keyed by path hash. */
	public function find_many( string $locale, array $path_hashes ): array;

	/** The languages that have at least one active address. */
	public function active_locales(): array;

	/**
	 * Saves a row as the active address of its object and language, only while that object has no active address in the language:
	 * a new row is inserted, a row with an id (one of the object's old addresses) is made active. The row's id; null when an
	 * address was already there (nothing is written); 0 when the write failed.
	 */
	public function activate_if_absent( array $row ): ?int;

	/** Changes a row's suggestion from the value read to a new one, only while it still holds that value; true when it did. */
	public function swap_suggestion( int $id, string $from, string $to ): bool;

	/** Turns every active address into a redirect; the number of rows changed, null when the write failed. */
	public function retire_active(): ?int;

	/** The pairs [ object id, locale ] that hold more than $limit redirects. */
	public function crowded( int $limit ): array;

	/** Inserts a row without an id, updates one with an id; returns the id, 0 when the write failed. */
	public function save( array $row ): int;

	public function delete( int $id ): void;

	public function delete_object( int $object_id ): void;

	/** Creates the table; false when it does not exist afterwards. */
	public function create(): bool;

	public function drop(): void;
}
