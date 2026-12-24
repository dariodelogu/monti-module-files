<?php

	return [
		/**
		 * Disks of the files. The names are fixed: "tmp" has the uploads not attached yet,
		 * "uploads" the attached ones.
		 *
		 * "path" is the absolute folder of the files. root_path() starts from the folder of the project.
		 * A folder outside the project is written in full, e.g. "/mnt/storage/uploads".
		 * "url" is the address prefix of the public files of the disk, null if they have none.
		 * It is used only for the files of the "uploads" disk that are not private. The files of
		 * "tmp" and the private files have fixed addresses ("/tmp/{name}" and "/uploads/{hash}"), and the route that serves "/uploads/..." doesn't read this value.
		 */
		"disks" => [
			"tmp" => [
				"path" => root_path("files/tmp"),
				"url" => null
			],
			"uploads" => [
				"path" => root_path("files/uploads"),
				"url" => "/uploads"
			]
		],

		/**
		 * Accepted types, with the extension the file is stored with.
		 */
		"allowed_mime_types" => [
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
		],

		/**
		 * How the files detached from a model and used by no other model are deleted:
		 * false soft deletes them, true deletes the record and the stored file permanently.
		 */
		"force_delete_detached" => false,

		/**
		 * How many uploads made without login a session remembers: it owns only the last ones.
		 */
		"session_uploads_limit" => 10
	];
