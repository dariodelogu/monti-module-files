<?php
	/**
	 * Uploader: files are uploaded when chosen (tmp disk), the form sends their ids in list order.
	 * They can be reordered by dragging and removed. The model saves them with HasFiles::syncFiles().
	 * The preview of a file not attached yet is the "url" of the response of the upload route.
	 * A module can add controls to each file listening to the events "filesUploader:itemBuilt" (detail: fieldName, file, item) and "filesUploader:itemRemoved" (detail: fieldName, file), fired on the element of the uploader.
	 *
	 * @var string $name                    Name of the field with the ids: "<name>[]"
	 * @var \Illuminate\Support\Collection $files   Files already attached to the model
	 * @var string $upload_url              Address that receives the upload (POST, field "files[]"). Required
	 * @var string $delete_url              Address that deletes an upload not attached yet (DELETE, field "files[]"), never detaches an attached file. Default: route files.delete_tmp, which deletes the uploads of the caller
	 */
	$name = $name ?? "files";
	$delete_url = $delete_url ?? url("files.delete_tmp");
	$files = $files ?? collect();
	$uploader_id = "files-uploader-" . \App\Classes\Str::rand_letters_string();
	$accepted_types = implode(",", array_keys(\App\Modules\Files\File::allowedMimeTypes()));
?>
<div id="<?=$uploader_id?>" class="files-uploader">
	<ul class="list-group mb-2 files-uploader-list"></ul>
	<div class="alert alert-danger d-none files-uploader-errors"></div>
	<label class="btn btn-outline-primary mb-0" for="<?=$uploader_id?>-picker">
		<i class="bi bi-paperclip"></i> <?=__("Add files")?>
	</label>
	<input type="file" id="<?=$uploader_id?>-picker" class="d-none files-uploader-picker" multiple accept="<?=$accepted_types?>">
	<div>
		<small>
			<?=__("Drag to reorder")?>.
			<?php if(\App\Modules\Files\File::maxSize() < PHP_INT_MAX): ?>
				<?=__("Maximum :size per file", ["size" => round(\App\Modules\Files\File::maxSize() / 1048576, 1) . " MB"])?>
			<?php endif; ?>
		</small>
	</div>
</div>

<?php $this->start_script() ?>
	<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.2/Sortable.min.js"></script>
<?php $this->stop_script(["id" => "sortable-js"]) ?>
<?php $this->start_script() ?>
	<script>
		document.addEventListener("DOMContentLoaded", function() {
			const uploader = document.getElementById("<?=$uploader_id?>");
			const fieldName = "<?=$name?>";
			const uploadUrl = <?=\App\Classes\Str::escape_js_value($upload_url)?>;
			const deleteUrl = <?=\App\Classes\Str::escape_js_value($delete_url)?>;
			const removeLabel = <?=\App\Classes\Str::escape_js_value(__("Remove"))?>;
			const uploadingLabel = <?=\App\Classes\Str::escape_js_value(__("Uploading"))?>;
			const uploadFailedLabel = <?=\App\Classes\Str::escape_js_value(__("Upload failed"))?>;
			const waitLabel = <?=\App\Classes\Str::escape_js_value(__("Wait for the uploads to finish"))?>;
			const csrfToken = document.querySelector('meta[name="CSRFToken"]').content;
			const requestHeaders = {
				"X-CSRF-TOKEN": csrfToken,
				"X-Requested-With": "XMLHttpRequest"
			};
			const list = uploader.querySelector(".files-uploader-list");
			const picker = uploader.querySelector(".files-uploader-picker");
			const errorsBox = uploader.querySelector(".files-uploader-errors");
			const existingFiles = <?=\App\Classes\Str::escape_js_value($files->map(fn($file) => $file->toUploaderData())->values())?>;
			let pendingUploads = 0;

			const createElement = function(tagName, className, text) {
				const element = document.createElement(tagName);
				element.className = className;
				if(text !== undefined) {
					element.textContent = text;
				}
				return element;
			};

			const formatFileSize = function(bytes) {
				if(bytes >= 1048576) {
					return (bytes / 1048576).toFixed(1) + " MB";
				}
				return Math.max(1, Math.round(bytes / 1024)) + " KB";
			};

			const showErrors = function(messages) {
				errorsBox.textContent = messages.join(" - ");
				errorsBox.classList.toggle("d-none", messages.length === 0);
			};

			//the events a module can listen to, to add its controls to the files
			const fireEvent = function(eventName, detail) {
				detail.fieldName = fieldName;
				uploader.dispatchEvent(new CustomEvent(eventName, {
					bubbles: true,
					detail: detail
				}));
			};

			const buildPreview = function(file) {
				const imageUrl = file.url;
				if(!file.isImage || !imageUrl) {
					const icon = createElement("i", "bi bi-file-earmark-text fs-1 text-muted");
					icon.style.cssText = "width: 64px; text-align: center;";
					return icon;
				}
				const preview = createElement("img", "rounded");
				preview.src = imageUrl;
				preview.alt = "";
				preview.style.cssText = "width: 64px; height: 64px; object-fit: cover;";
				return preview;
			};

			//an upload nobody attached yet is deleted now, the attached ones when the form is saved
			const deleteTmpFile = function(file) {
				const body = new URLSearchParams();
				body.append("files[]", file.id);
				fetch(deleteUrl, {
					method: "DELETE",
					headers: requestHeaders,
					body: body
				});
			};

			//the item of a file: handle, preview, name, id for the form, remove button
			const buildItem = function(file) {
				const item = createElement("li", "list-group-item d-flex align-items-center gap-3");
				item.dataset.fileId = file.id;

				const handle = createElement("i", "bi bi-grip-vertical fs-4 text-muted files-uploader-handle");
				handle.style.cursor = "grab";

				const info = createElement("div", "flex-fill text-break");
				info.append(
					createElement("div", "", file.name),
					createElement("small", "text-muted", formatFileSize(file.size))
				);

				const idInput = document.createElement("input");
				idInput.type = "hidden";
				idInput.name = fieldName + "[]";
				idInput.value = file.id;

				item.append(handle, buildPreview(file), info, idInput);

				//a module can add its controls to the item, before the remove button
				fireEvent("filesUploader:itemBuilt", {
					file: file,
					item: item
				});

				const removeButton = createElement("button", "btn btn-sm btn-outline-danger");
				removeButton.type = "button";
				removeButton.title = removeLabel;
				removeButton.appendChild(createElement("i", "bi bi-trash"));
				removeButton.addEventListener("click", function() {
					item.remove();
					fireEvent("filesUploader:itemRemoved", {
						file: file
					});
					if(file.isTmp) {
						deleteTmpFile(file);
					}
				});
				item.appendChild(removeButton);
				return item;
			};

			//the placeholder is shown while the file is uploading, then replaced by the item of the saved file
			const uploadFile = async function(file) {
				const placeholder = createElement("li", "list-group-item d-flex align-items-center gap-3 text-muted");
				placeholder.append(
					createElement("span", "spinner-border spinner-border-sm"),
					uploadingLabel + ": " + file.name
				);
				list.appendChild(placeholder);
				pendingUploads++;
				const body = new FormData();
				body.append("files[]", file);
				try {
					const response = await fetch(uploadUrl, {
						method: "POST",
						headers: requestHeaders,
						body: body
					});
					const result = await response.json();
					result.files.forEach(function(savedFile) {
						placeholder.replaceWith(buildItem(savedFile));
					});
					return result.errors;
				}
				catch(error) {
					return [file.name + ": " + uploadFailedLabel];
				}
				finally {
					//still there when the upload failed
					placeholder.remove();
					pendingUploads--;
				}
			};

			existingFiles.forEach(function(file) {
				list.appendChild(buildItem(file));
			});
			new Sortable(list, {
				handle: ".files-uploader-handle",
				animation: 150
			});

			picker.addEventListener("change", async function() {
				const uploads = Array.from(picker.files).map(uploadFile);
				picker.value = "";
				const results = await Promise.all(uploads);
				showErrors(results.flat());
			});

			//the form can't be sent while a file is uploading: its id would be missing
			const form = uploader.closest("form");
			if(form) {
				form.addEventListener("submit", function(event) {
					if(pendingUploads > 0) {
						event.preventDefault();
						showErrors([waitLabel]);
					}
				});
			}
		});
	</script>
<?php $this->stop_script() ?>
