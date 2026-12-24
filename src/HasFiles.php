<?php
	namespace App\Modules\Files;

	/**
	 * Files attached to a model, in order, through the table models_files.
	 */
	trait HasFiles {

		/**
		 * Value of models_files.model_type for this model.
		 *
		 * @return string
		 */
		private function getFilesModelType(): string {
			return "\\" . static::class;
		}

		/**
		 * Whether who is asking can read a private file of this model. Nobody by default:
		 * override it in the model.
		 *
		 * @param File $file Private file attached to the model
		 *
		 * @return bool
		 */
		public function canReadPrivateFile(File $file): bool {
			return false;
		}

		/**
		 * Files attached to the model, in order.
		 */
		public function files() {
			return $this->belongsToMany(File::class, "models_files", "model_id", "file_id")
				->wherePivot("model_type", $this->getFilesModelType())
				->withPivot("order_index")
				->orderBy("models_files.order_index", "asc");
		}

		/**
		 * Attaches files after the ones the model has. Tmp files move to the uploads disk.
		 * Ids (from a request): only own tmp uploads and files already attached to the model.
		 * File models (from the controller, e.g. store_uploads, or an existing file): any disk.
		 * A tmp file must always be an upload of the logged user.
		 *
		 * @param array<int|string|File> $files Ids or File models, in the order to attach
		 *
		 * @return File[] The accepted files, in the given order
		 */
		public function attachFiles(array $files): array {
			$model_type = $this->getFilesModelType();
			$attached_ids = $this->files()->pluck("files.id")->all();
			$files_to_attach = $this->getFilesToAttach($files, $attached_ids);

			//the new files go after the last one of the model
			$last_order_index = \DB::table("models_files")
				->where("model_id", $this->id)
				->where("model_type", $model_type)
				->max("order_index");
			$order_index = $last_order_index === null ? 0 : $last_order_index + 1;

			$attached_files = [];
			foreach($files_to_attach as $file) {
				//a file already attached stays where it is
				if(in_array($file->id, $attached_ids)) {
					$attached_files[] = $file;
					continue;
				}
				//a new upload leaves the tmp disk, if it can't move it is not attached
				$is_moved = $file->disk !== File::DISK_TMP
					|| $file->moveToDisk(File::DISK_UPLOADS, File::createPath(basename($file->path)));
				if(!$is_moved) {
					continue;
				}
				\DB::table("models_files")->insert([
					"file_id" => $file->id,
					"model_id" => $this->id,
					"model_type" => $model_type,
					"order_index" => $order_index
				]);
				$order_index++;
				$attached_files[] = $file;
			}
			$this->unsetRelation("files");
			return $attached_files;
		}

		/**
		 * Detaches files. A file no other model uses is soft deleted, or permanently deleted
		 * (record and stored file) with $force_delete.
		 *
		 * @param array<int|string> $files_ids
		 * @param bool|null $force_delete Null: config("files.force_delete_detached"), false by default
		 *
		 * @return void
		 */
		public function detachFiles(array $files_ids, ?bool $force_delete = null): void {
			$force_delete = $force_delete ?? (bool)config("files.force_delete_detached", false);
			$files_ids = array_values(array_unique(array_filter(array_map("intval", $files_ids))));
			if(empty($files_ids)) {
				return;
			}
			//the link with this model only: other models keep their files
			\DB::table("models_files")
				->where("model_id", $this->id)
				->where("model_type", $this->getFilesModelType())
				->whereIn("file_id", $files_ids)
				->delete();
			foreach(File::whereIn("id", $files_ids)->get() as $file) {
				//a file another model still uses is not deleted
				if(\DB::table("models_files")->where("file_id", $file->id)->exists()) {
					continue;
				}
				if($force_delete) {
					$file->purge();
				}
				else {
					$file->delete();
				}
			}
			$this->unsetRelation("files");
		}

		/**
		 * Makes the files of the model the given ids, in order: attachFiles() for the new ones,
		 * detachFiles() for the others. Run it in the transaction that saves the model.
		 *
		 * @param array $files_ids Ids in the order to keep
		 * @param bool|null $force_delete Null: config("files.force_delete_detached"), false by default
		 *
		 * @return void
		 */
		public function syncFiles(array $files_ids, ?bool $force_delete = null): void {
			$files_ids_before = $this->files()->pluck("files.id")->all();
			$kept_files = $this->attachFiles($files_ids);

			//attachFiles keeps the order of the files already attached: set the one of the given ids
			foreach($kept_files as $order_index => $file) {
				\DB::table("models_files")
					->where("file_id", $file->id)
					->where("model_id", $this->id)
					->where("model_type", $this->getFilesModelType())
					->update(["order_index" => $order_index]);
			}

			//the files that were attached and are not in the list anymore
			$kept_ids = array_map(fn(File $file) => $file->id, $kept_files);
			$this->detachFiles(array_diff($files_ids_before, $kept_ids), $force_delete);
			$this->unsetRelation("files");
		}

		/**
		 * Accepted items of attachFiles, without duplicates.
		 * A tmp file only if the logged user uploaded it. A file of another disk if the controller
		 * gave the model, or if it is already attached to this model: an id from a request can't
		 * attach the file of another model.
		 *
		 * @param array<int|string|File> $files
		 * @param int[] $attached_ids Files already attached to the model
		 *
		 * @return File[]
		 */
		private function getFilesToAttach(array $files, array $attached_ids): array {
			//one query for all the ids, the tmp files included
			$requested_ids = array_map("intval", array_filter($files, fn($item) => !($item instanceof File)));
			$loaded_files = File::withoutGlobalScope("exclude_tmp")->whereIn("id", $requested_ids)->get()->keyBy("id");

			$files_to_attach = [];
			foreach($files as $item) {
				$is_model = $item instanceof File;
				$file = $is_model ? $item : $loaded_files->get((int)$item);
				if($file === null || isset($files_to_attach[$file->id])) {
					continue;
				}
				if($file->disk === File::DISK_TMP) {
					$is_allowed = $file->isOwnUpload();
				}
				else {
					$is_allowed = $is_model || in_array($file->id, $attached_ids);
				}
				if($is_allowed) {
					$files_to_attach[$file->id] = $file;
				}
			}
			return array_values($files_to_attach);
		}
	}
