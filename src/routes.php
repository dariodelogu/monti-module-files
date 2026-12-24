<?php
	//public files of the "uploads" disk, same address in every language
	//preview of the uploads not attached yet: only who uploaded the file sees it
	router()->get("/tmp/{name:[a-f0-9]+\.[a-z0-9]+}", "\App\Modules\Files\Files@show_tmp")->name("files.show_tmp")->withoutLanguage();

	//deletes the uploads not attached yet of who calls it, it is the default delete_url of the uploader
	router()->delete("/tmp", "\App\Modules\Files\Files@delete_tmp")->name("files.delete_tmp")->withoutLanguage();

	//private files by hash, read by who the model they are attached to allows
	router()->get("/uploads/{hash:[a-f0-9]+}", "\App\Modules\Files\Files@show_private")->name("files.show_private")->withoutLanguage();

	//the routes that upload the files are set by the modules that use the files, with their permissions
	router()->get("/uploads/{year:[0-9]{4}}/{month:[0-9]{2}}/{name:[a-f0-9]+\.[a-z0-9]+}", "\App\Modules\Files\Files@show")->name("files.show")->withoutLanguage();
