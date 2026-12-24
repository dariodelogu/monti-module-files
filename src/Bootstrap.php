<?php
	namespace App\Modules\Files;

	class Bootstrap {

		public function init() {
			new Files()->load_routes();
			\App\System\MVC\View\View::addModuleSourcePath(__DIR__ . "/views", "Files");
			\App\System\CLI::register([
				"files:prune-tmp" => CLI\PruneTmp::class,
			]);
			\App\System\Project::pushModule("Files", Files::class);
		}
	}
