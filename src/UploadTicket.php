<?php
	namespace App\Modules\Files;

	use App\System\Cache;

	class UploadTicket {

		/** Seconds the ticket can be used. */
		public const LIFETIME = 600;

		/**
		 * Valid for LIFETIME seconds.
		 * @param      int  $user_id  User id
		 * @return     string
		 */
		public static function create(int $user_id): string {
			$ticket = bin2hex(random_bytes(32));
			Cache::set(self::getCacheKey($ticket), $user_id, self::LIFETIME);
			return $ticket;
		}

		/**
		 * @return int|null Id of the user, null if the ticket is unknown, expired or already used
		 */
		public static function consume(string $ticket): ?int {
			$cache_key = self::getCacheKey($ticket);
			$user_id = Cache::get($cache_key);
			if($user_id === null) {
				return null;
			}
			//a ticket that can't be removed could be used again
			if(!Cache::getAdapter()->removeItem($cache_key)) {
				return null;
			}
			return (int)$user_id;
		}

		//only the hash is stored
		/**
		 * Only the hash of the ticket is stored.
		 * @param      string  $ticket  Ticket
		 * @return     string
		 */
		private static function getCacheKey(string $ticket): string {
			return "files_ticket_" . sha1($ticket);
		}
	}