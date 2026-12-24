<?php
	namespace App\Modules\Files;

	class File extends \App\System\MVC\Model {

		use \Illuminate\Database\Eloquent\SoftDeletes;

		/**
		 * Disks of the files: temporary and definitive.
		 */
		public const DISK_TMP = "tmp";
		public const DISK_UPLOADS = "uploads";

		/** Key of the session with the ids of the uploads made without login. */
		private const SESSION_UPLOADS_KEY = "files_own_uploads";

		protected $casts = [
			"size" => "integer",
			"is_private" => "boolean",
		];

		/**
		 * Hides the temporary files from the queries, sets a unique hash on the new ones.
		 */
		protected static function booted() {
			static::addGlobalScope("exclude_tmp", function($query) {
				$query->where("files.disk", "!=", self::DISK_TMP);
			});
			//unique hash, the address of private files (/uploads/HASH)
			static::creating(function(File $file) {
				$file->hash = $file->hash ?? bin2hex(random_bytes(20));
			});
		}

		/**
		 * The disks: "path" is the folder on the server, "url" the public prefix (null if not served).
		 * Both folders are outside the public one and are sent by Files::show() and Files::show_tmp().
		 * Override them in config/files.php with the key "disks".
		 *
		 * @return array<string, array{path: string, url: string|null}>
		 */
		public static function disks(): array {
			return config("files.disks", [
				self::DISK_TMP => [
					"path" => root_path("files/tmp"),
					"url" => null
				],
				self::DISK_UPLOADS => [
					"path" => root_path("files/uploads"),
					"url" => "/uploads"
				]
			]);
		}

		/**
		 * Accepted types with the stored extension. SVG is excluded: it can run scripts.
		 * Override them in config/files.php with the key "allowed_mime_types".
		 *
		 * @return array<string, string>
		 */
		public static function allowedMimeTypes(): array {
			return config("files.allowed_mime_types", [
				"image/jpeg" => "jpg",
				"image/png" => "png",
				"image/gif" => "gif",
				"image/webp" => "webp",
				"image/avif" => "avif",
				"image/bmp" => "bmp",
				"application/pdf" => "pdf",
				"application/msword" => "doc",
				"application/vnd.ms-excel" => "xls",
				"application/vnd.ms-powerpoint" => "ppt",
				"application/vnd.openxmlformats-officedocument.wordprocessingml.document" => "docx",
				"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" => "xlsx",
				"application/vnd.openxmlformats-officedocument.presentationml.presentation" => "pptx",
				"application/vnd.oasis.opendocument.text" => "odt",
				"application/vnd.oasis.opendocument.spreadsheet" => "ods",
				"application/vnd.oasis.opendocument.presentation" => "odp",
				"application/rtf" => "rtf",
				"text/rtf" => "rtf",
				"text/plain" => "txt",
				"text/csv" => "csv",
				"application/zip" => "zip",
				"audio/mpeg" => "mp3",
				"audio/x-wav" => "wav",
				"audio/ogg" => "ogg",
				"audio/x-m4a" => "m4a",
				"video/mp4" => "mp4",
				"video/webm" => "webm",
				"video/quicktime" => "mov"
			]);
		}

		/**
		 * How many uploads made without login a session remembers.
		 * Override it in config/files.php with the key "session_uploads_limit".
		 *
		 * @return int
		 */
		public static function sessionUploadsLimit(): int {
			return (int)config("files.session_uploads_limit", 10);
		}

		/**
		 * Biggest file accepted, in bytes: the smaller of upload_max_filesize and post_max_size.
		 * To raise it, change the PHP configuration (and client_max_body_size of nginx).
		 *
		 * @return int PHP_INT_MAX if PHP has no limit
		 */
		public static function maxSize(): int {
			$limits = array_filter([
				ini_parse_quantity((string)ini_get("upload_max_filesize")),
				ini_parse_quantity((string)ini_get("post_max_size"))
			]);
			return empty($limits) ? PHP_INT_MAX : min($limits);
		}

		/**
		 * Path inside the "uploads" disk for a new file: Y/m/name. The "tmp" disk is flat.
		 *
		 * @param string $stored_name Name of the stored file
		 *
		 * @return string
		 */
		public static function createPath(string $stored_name): string {
			return date("Y/m/") . $stored_name;
		}

		/**
		 * Absolute path of the file on the server.
		 *
		 * @return string
		 */
		public function getAbsolutePathAttribute(): string {
			return self::disks()[$this->disk]["path"] . "/" . $this->path;
		}

		/**
		 * Address of the file: route files.show_tmp (tmp, seen only by who uploaded it), /uploads/HASH (private), disk path (others).
		 *
		 * @return string|null Null if the disk is not served
		 */
		public function getUrlAttribute(): ?string {
			if($this->disk === self::DISK_TMP) {
				return url("files.show_tmp", ["name" => $this->path]);
			}
			if($this->is_private) {
				return "/uploads/" . $this->hash;
			}
			$disk_url = self::disks()[$this->disk]["url"] ?? null;
			return $disk_url === null ? null : $disk_url . "/" . $this->path;
		}

		/**
		 * Whether the file is an image.
		 *
		 * @return bool
		 */
		public function getIsImageAttribute(): bool {
			return str_starts_with($this->mime_type, "image/");
		}

		/**
		 * Whether the file is a temporary upload of who is asking: only they can attach, see or delete it.
		 * A logged user owns the uploads they made. Without login the owner is the session that made the upload.
		 *
		 * @return bool
		 */
		public function isOwnUpload(): bool {
			if($this->disk !== self::DISK_TMP) {
				return false;
			}
			$user_id = self::loggedUserId();
			if($user_id > 0) {
				return (int)$this->creation_user === $user_id;
			}
			return in_array((int)$this->id, (array)\Session::get(self::SESSION_UPLOADS_KEY, []), true);
		}

		/**
		 * Id of the logged user, 0 if nobody or if the project has no login ("Auth" class).
		 *
		 * @return int
		 */
		public static function loggedUserId(): int {
			return class_exists("Auth") ? (int)\Auth::id() : 0;
		}

		/**
		 * Remembers in the session an upload made without login, so that only that session owns it.
		 * It keeps the last uploads only.
		 */
		public function rememberInSession(): void {
			$upload_ids = (array)\Session::get(self::SESSION_UPLOADS_KEY, []);
			$upload_ids[] = (int)$this->id;
			\Session::set(self::SESSION_UPLOADS_KEY, array_slice($upload_ids, -self::sessionUploadsLimit()));
		}

		/**
		 * Moves the file to another disk and updates the record.
		 *
		 * @param string $disk
		 * @param string $path Path inside the disk
		 *
		 * @return bool False if the file can't be moved
		 */
		public function moveToDisk(string $disk, string $path): bool {
			$destination = self::disks()[$disk]["path"] . "/" . $path;
			$destination_folder = dirname($destination);
			if(!is_dir($destination_folder) && !@mkdir($destination_folder, 0775, true)) {
				return false;
			}
			if(!@rename($this->absolute_path, $destination)) {
				return false;
			}
			$this->disk = $disk;
			$this->path = $path;
			return $this->save();
		}

		/**
		 * Deletes an unattached upload: the file and its record. Only for the tmp disk.
		 *
		 * @return void
		 *
		 * @throws \LogicException If the file is not in the tmp disk
		 */
		public function purgeTmp(): void {
			if($this->disk !== self::DISK_TMP) {
				throw new \LogicException("Only the files of the tmp disk can be purged");
			}
			if(is_file($this->absolute_path)) {
				unlink($this->absolute_path);
			}
			$this->forceDelete();
		}

		/**
		 * Deletes the stored file and its record, on any disk.
		 * To keep the record and the file use delete(), a soft delete.
		 *
		 * @return void
		 */
		public function purge(): void {
			if(is_file($this->absolute_path)) {
				unlink($this->absolute_path);
			}
			$this->forceDelete();
		}

		/**
		 * Data for the uploader.
		 *
		 * @return array
		 */
		public function toUploaderData(): array {
			return [
				"id" => $this->id,
				"name" => $this->name,
				"size" => $this->size,
				"url" => $this->url,
				"isImage" => $this->is_image,
				"isTmp" => $this->disk === self::DISK_TMP
			];
		}
	}