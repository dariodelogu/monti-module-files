<?php
	namespace App\Modules\Files;

	use App\System\Http\ServerRequest;
	use Illuminate\Database\Schema\Blueprint;

	class Files extends \App\System\MVC\Controller {

		public function setup(array $options = []) {
			$this->copyResources("Files", [
				"only" => [
					"config"
				]
			]);
		}

		public function setupDatabase(array $options = []) {
			$schema = \App\System\Database::schema();

			if(!$schema->hasTable("files")) {
				$schema->create("files", function(Blueprint $table) {
					$table->integer("id", true);
					$table->string("name");
					$table->string("path");
					$table->string("hash", 40);
					$table->boolean("is_private")->default(false);
					$table->string("extension", 10)->default("");
					$table->string("mime_type", 100);
					$table->integer("size")->default(0);
					$table->string("disk", 50);
					$table->enum("orientation", [
						"v",
						"h",
						"s"
					])->nullable();
					$table->dateTime("created_at")->useCurrent();
					$table->dateTime("updated_at")->useCurrent()->useCurrentOnUpdate();
					$table->dateTime("deleted_at")->nullable();
					$table->integer("creation_user")->default(0);
					$table->integer("deletion_user")->nullable();
					$table->index("disk");
					$table->unique("hash");
				});
			}

			if(!$schema->hasTable("models_files")) {
				$schema->create("models_files", function(Blueprint $table) {
					$table->integer("file_id");
					$table->integer("model_id");
					$table->string("model_type");
					$table->integer("order_index")->default(0);
					$table->dateTime("created_at")->useCurrent();
					$table->primary(["file_id", "model_id", "model_type"]);
					$table->index(["model_id", "model_type"]);
				});
			}
		}

		/**
		 * Stores the files of the field "files" in the tmp disk and answers with the data of the uploader.
		 * Call it from the upload route of your module, after its own checks.
		 *
		 * @return array{files: array, errors: array<string>}
		 */
		public function upload(ServerRequest $request) {
			$result = $this->store_uploads($request);
			return [
				"files" => array_map(fn(File $file) => $file->toUploaderData(), $result["files"]),
				"errors" => $result["errors"]
			];
		}

		/**
		 * Stores the files of a request field in the tmp disk. Rejected files go in "errors".
		 * Attach the files with HasFiles::attachFiles, which moves them to the uploads disk.
		 *
		 * Example: $result = (new Files())->store_uploads($request, "avatar");
		 *          $author->attachFiles($result["files"]);
		 *
		 * @param ServerRequest $request
		 * @param string        $field   Name of the field of the files
		 * @return array{files: File[], errors: array<string>}
		 */
		public function store_uploads(ServerRequest $request, string $field = "files"): array {
			$uploaded_files = $request->getUploadedFiles()[$field] ?? [];
			if(!is_array($uploaded_files)) {
				$uploaded_files = [$uploaded_files];
			}
			$files = [];
			$errors = [];
			foreach($uploaded_files as $uploaded_file) {
				$client_name = (string)$uploaded_file->getClientFilename();
				$error = $this->getUploadError($uploaded_file);
				if($error !== null) {
					$errors[] = $client_name . ": " . $error;
					continue;
				}
				$file = $this->storeInTmp($uploaded_file);
				if($file === null) {
					$errors[] = $client_name . ": " . __("The file can't be saved");
					continue;
				}
				$files[] = $file;
			}
			return [
				"files" => $files,
				"errors" => $errors
			];
		}

		/**
		 * Deletes the tmp uploads of the caller ("files": ids). Default delete_url of the uploader.
		 * Attached files are never deleted here: they are detached with HasFiles::syncFiles.
		 *
		 * @return bool
		 */
		public function delete_tmp(ServerRequest $request) {
			$ids = array_map("intval", (array)$request->input("files", []));
			$tmp_files = File::withoutGlobalScope("exclude_tmp")
				->whereIn("id", $ids)
				->where("disk", File::DISK_TMP)
				->get();
			foreach($tmp_files as $file) {
				if($file->isOwnUpload()) {
					$file->purgeTmp();
				}
			}
			return true;
		}

		/**
		 * Sends a public file of the "uploads" disk. Private files are in show_private.
		 *
		 * @param string $year
		 * @param string $month
		 * @param string $name Name of the stored file
		 */
		public function show(string $year, string $month, string $name) {
			$file = File::where("disk", File::DISK_UPLOADS)
				->where("is_private", false)
				->where("path", $year . "/" . $month . "/" . $name)
				->first();
			abort_if($file === null, 404);
			//the name changes with the content: long cache
			$this->sendFile($file, "public, max-age=31536000, immutable");
		}

		/**
		 * Route of /uploads/HASH: sends a private file if one of the models it is attached to allows it
		 * with canReadPrivateFile, otherwise 404. Public files are in show.
		 *
		 * @param string $hash Unique hash of the file
		 */
		public function show_private(string $hash) {
			$file = File::where("hash", $hash)
				->where("is_private", true)
				->first();
			abort_if($file === null || !$this->canReadPrivateFile($file), 404);
			$this->sendFile($file, "private, no-cache");
		}

		/**
		 * Whether one of the models the file is attached to lets who is asking read it.
		 */
		private function canReadPrivateFile(File $file): bool {
			$attachments = \DB::table("models_files")->where("file_id", $file->id)->get();
			foreach($attachments as $attachment) {
				$model_class = $attachment->model_type;
				if(!class_exists($model_class) || !in_array(HasFiles::class, class_uses_recursive($model_class))) {
					continue;
				}
				$model = $model_class::find($attachment->model_id);
				if($model !== null && $model->canReadPrivateFile($file)) {
					return true;
				}
			}
			return false;
		}

		/**
		 * Sends a file of the tmp disk, only to who uploaded it.
		 *
		 * @param string $name Name of the stored file
		 */
		public function show_tmp(string $name) {
			$file = File::withoutGlobalScope("exclude_tmp")
				->where("disk", File::DISK_TMP)
				->where("path", $name)
				->first();
			abort_if($file === null || !$file->isOwnUpload(), 404);
			$this->sendFile($file, "private, no-cache");
		}

		/**
		 * Sends a file and ends the request, with 304 if the browser has the last version.
		 *
		 * @param File   $file
		 * @param string $cache_control Value of the Cache-Control header
		 */
		private function sendFile(File $file, string $cache_control): void {
			abort_if(!is_file($file->absolute_path), 404);
			$last_modified = filemtime($file->absolute_path);
			header("Cache-Control: " . $cache_control);
			header("Last-Modified: " . gmdate("D, d M Y H:i:s", $last_modified) . " GMT");
			if(strtotime($_SERVER["HTTP_IF_MODIFIED_SINCE"] ?? "") >= $last_modified) {
				http_response_code(304);
				exit();
			}
			header("Content-Type: " . $file->mime_type);
			header("X-Content-Type-Options: nosniff");
			header("Content-Length: " . filesize($file->absolute_path));
			readfile($file->absolute_path);
			exit();
		}

		/**
		 * Mime type read from the content: the one sent by the browser can't be trusted.
		 */
		private function readMimeType(\Psr\Http\Message\UploadedFileInterface $uploaded_file): ?string {
			$temporary_path = $uploaded_file->getStream()->getMetadata("uri");
			$mime_type = finfo_file(finfo_open(FILEINFO_MIME_TYPE), $temporary_path);
			return $mime_type === false ? null : $mime_type;
		}

		/**
		 * Why an uploaded file can't be accepted.
		 *
		 * @return string|null Null if it's fine
		 */
		private function getUploadError(\Psr\Http\Message\UploadedFileInterface $uploaded_file): ?string {
			if($uploaded_file->getError() !== UPLOAD_ERR_OK) {
				return __("Upload failed, the file may be too big for the server");
			}
			if($uploaded_file->getSize() > File::maxSize()) {
				return __("The file is too big");
			}
			if(!isset(File::allowedMimeTypes()[$this->readMimeType($uploaded_file)])) {
				return __("File type not allowed");
			}
			return null;
		}

		/**
		 * Moves a valid upload to the tmp disk with a random name and creates its record.
		 *
		 * @return File|null Null if the file can't be written
		 */
		private function storeInTmp(\Psr\Http\Message\UploadedFileInterface $uploaded_file): ?File {
			$mime_type = $this->readMimeType($uploaded_file);
			$extension = File::allowedMimeTypes()[$mime_type];
			$tmp_folder = File::disks()[File::DISK_TMP]["path"];
			if(!is_dir($tmp_folder) && !@mkdir($tmp_folder, 0775, true)) {
				return null;
			}
			$stored_name = bin2hex(random_bytes(16)) . "." . $extension;
			$uploaded_file->moveTo($tmp_folder . "/" . $stored_name);

			$file = new File();
			$file->name = mb_substr(basename((string)$uploaded_file->getClientFilename()), 0, 255);
			$file->path = $stored_name;
			$file->extension = $extension;
			$file->mime_type = $mime_type;
			$file->size = $uploaded_file->getSize();
			$file->disk = File::DISK_TMP;
			$image_size = str_starts_with($mime_type, "image/") ? @getimagesize($tmp_folder . "/" . $stored_name) : false;
			if(is_array($image_size)) {
				//vertical, horizontal or square
				$file->orientation = $image_size[0] > $image_size[1] ? "h" : ($image_size[1] > $image_size[0] ? "v" : "s");
			}
			$file->save();
			//without login the session is the owner
			if(File::loggedUserId() === 0) {
				$file->rememberInSession();
			}
			return $file;
		}
	}