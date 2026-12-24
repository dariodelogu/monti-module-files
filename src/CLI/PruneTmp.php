<?php
	namespace App\Modules\Files\CLI;

	use App\Modules\Files\File;
	use App\System\CLI\Command;
	use App\System\CLI\Console;

	/**
	 * Deletes the old uploads of the tmp disk that no model attached (form closed, upload removed without saving).
	 * It never touches the uploads disk. It can be scheduled, e.g. with a cron job:
	 *
	 *   php monti files:prune-tmp [--hours=N]
	 *
	 * Options:
	 *   --hours=N  minimum age in hours of the uploads to delete, 24 by default
	 */
	class PruneTmp extends Command {

		/**
		 * Default of --hours.
		 */
		private const DEFAULT_HOURS = 24;

		/**
		 * Description shown in the commands list.
		 *
		 * @return string
		 */
		public function description(): string {
			return "Deletes the temporary uploads (tmp disk) that no model attached and are older than --hours, 24 by default. Never touches the saved files [--hours=24]";
		}

		/**
		 * Deletes the old uploads of the tmp disk, with or without a record.
		 *
		 * @param Console $console
		 * @param array   $arguments Arguments after the command name
		 *
		 * @return int 0 on success, 1 if the options are not valid
		 */
		public function handle(Console $console, array $arguments): int {
			//--hours=N, the last one wins
			$hours = self::DEFAULT_HOURS;
			foreach($arguments as $argument) {
				if(str_starts_with($argument, "--hours=")) {
					$hours = (int)substr($argument, strlen("--hours="));
				}
			}
			if($hours < 1) {
				$console->failure("Invalid --hours", "It must be a positive number");
				return 1;
			}
			$limit = \Carbon\Carbon::now()->subHours($hours);

			//records of the tmp disk with their files
			$old_files = File::withoutGlobalScope("exclude_tmp")
				->where("disk", File::DISK_TMP)
				->where("created_at", "<", $limit)
				->get();
			foreach($old_files as $file) {
				$file->purgeTmp();
			}

			//files in the tmp folder without a record
			$orphans_count = 0;
			$tmp_folder = File::disks()[File::DISK_TMP]["path"];
			foreach(glob($tmp_folder . "/*") ?: [] as $path) {
				$is_old = filemtime($path) < $limit->timestamp;
				//a recent file may still be waiting for its record
				$has_record = File::withoutGlobalScope("exclude_tmp")
					->where("disk", File::DISK_TMP)
					->where("path", basename($path))
					->exists();
				if(is_file($path) && $is_old && !$has_record && unlink($path)) {
					$orphans_count++;
				}
			}

			$console->success("Uploads removed", $old_files->count() . " records, " . $orphans_count . " files without a record (older than " . $hours . " hours)");
			return 0;
		}
	}
