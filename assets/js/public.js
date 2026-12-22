/**
 * Sistema Arte - Frontend Scripts
 * Drag & drop multiple file upload, phone mask, character counters, and edit modal.
 */
(function () {
	"use strict";

	function formatPhone(value) {
		const digits = value.replace(/\D/g, "").slice(0, 11);

		if (digits.length <= 2) {
			return digits.length ? "(" + digits : "";
		}

		if (digits.length <= 7) {
			return "(" + digits.slice(0, 2) + ") " + digits.slice(2);
		}

		if (digits.length <= 10) {
			return "(" + digits.slice(0, 2) + ") " + digits.slice(2, 6) + "-" + digits.slice(6);
		}

		return "(" + digits.slice(0, 2) + ") " + digits.slice(2, 7) + "-" + digits.slice(7);
	}

	function formatFileSize(bytes) {
		if (bytes === 0) return "0 Bytes";
		const k = 1024;
		const sizes = ["Bytes", "KB", "MB", "GB"];
		const i = Math.floor(Math.log(bytes) / Math.log(k));
		return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + " " + sizes[i];
	}

	function initPhoneMasks() {
		const phoneInputs = document.querySelectorAll(".arte-phone-input");

		phoneInputs.forEach(function (input) {
			input.addEventListener("input", function () {
				input.value = formatPhone(input.value);
			});

			if (input.value) {
				input.value = formatPhone(input.value);
			}
		});
	}

	function initCharacterCounters() {
		const textareas = document.querySelectorAll("textarea[data-counter-id]");

		textareas.forEach(function (textarea) {
			const counterId = textarea.getAttribute("data-counter-id");
			const counter = document.getElementById(counterId);

			if (!counter) return;

			function updateCounter() {
				const length = textarea.value.length;
				const max = textarea.getAttribute("maxlength");
				counter.textContent = length;

				if (max && length >= parseInt(max, 10) * 0.9) {
					counter.classList.add("arte-counter-warning");
				} else {
					counter.classList.remove("arte-counter-warning");
				}
			}

			textarea.addEventListener("input", updateCounter);
			updateCounter();
		});
	}

	/**
	 * Setup interactive multi-file upload dropzone.
	 */
	function initFileUpload(wrapper) {
		if (!wrapper) return;

		const fileInput = wrapper.querySelector('input[type="file"]');
		const dropBox = wrapper.querySelector(".arte-upload-box");
		const fileListContainer = wrapper.querySelector(".arte-upload__file-list");

		if (!fileInput || !dropBox || !fileListContainer) return;

		// Use DataTransfer to manage the files collection
		let dt = new DataTransfer();

		function renderFiles() {
			fileListContainer.innerHTML = "";

			if (dt.files.length === 0) {
				return;
			}

			Array.from(dt.files).forEach(function (file, index) {
				const item = document.createElement("div");
				item.className = "arte-file-item";

				const info = document.createElement("div");
				info.className = "arte-file-item__info";

				if (file.type && file.type.startsWith("image/")) {
					const thumb = document.createElement("img");
					thumb.className = "arte-file-thumb";
					thumb.src = URL.createObjectURL(file);
					thumb.alt = file.name;
					info.appendChild(thumb);
				} else {
					const icon = document.createElement("i");
					icon.className = "fa-solid fa-file arte-file-item__icon";
					info.appendChild(icon);
				}

				const nameSpan = document.createElement("span");
				nameSpan.className = "arte-file-item__name";
				nameSpan.textContent = file.name;
				nameSpan.title = file.name;
				info.appendChild(nameSpan);

				const sizeSpan = document.createElement("span");
				sizeSpan.className = "arte-file-item__size";
				sizeSpan.textContent = "(" + formatFileSize(file.size) + ")";
				info.appendChild(sizeSpan);

				item.appendChild(info);

				const removeBtn = document.createElement("button");
				removeBtn.type = "button";
				removeBtn.className = "arte-file-item__remove";
				removeBtn.title = "Remover arquivo";
				removeBtn.innerHTML = '<i class="fa-solid fa-xmark"></i>';

				removeBtn.addEventListener("click", function (e) {
					e.preventDefault();
					e.stopPropagation();
					removeFile(index);
				});

				item.appendChild(removeBtn);
				fileListContainer.appendChild(item);
			});
		}

		function removeFile(indexToRemove) {
			const newDt = new DataTransfer();
			Array.from(dt.files).forEach(function (file, i) {
				if (i !== indexToRemove) {
					newDt.items.add(file);
				}
			});
			dt = newDt;
			fileInput.files = dt.files;
			renderFiles();
		}

		function handleFiles(files) {
			const maxFileSize = 10 * 1024 * 1024; // 10MB
			let exceeded = false;

			Array.from(files).forEach(function (file) {
				if (file.size > maxFileSize) {
					alert("O arquivo " + file.name + " ultrapassa o limite de 10MB e não pôde ser adicionado.");
					exceeded = true;
					return;
				}

				// Avoid exact duplicates
				const alreadyAdded = Array.from(dt.files).some(function (existing) {
					return existing.name === file.name && existing.size === file.size;
				});

				if (!alreadyAdded) {
					dt.items.add(file);
				}
			});

			fileInput.files = dt.files;
			renderFiles();
		}

		fileInput.addEventListener("change", function () {
			if (fileInput.files && fileInput.files.length) {
				handleFiles(fileInput.files);
			}
		});

		// Drag & Drop
		["dragenter", "dragover"].forEach(function (eventName) {
			dropBox.addEventListener(eventName, function (e) {
				e.preventDefault();
				e.stopPropagation();
				dropBox.classList.add("is-dragover");
			});
		});

		["dragleave", "drop"].forEach(function (eventName) {
			dropBox.addEventListener(eventName, function (e) {
				e.preventDefault();
				e.stopPropagation();
				dropBox.classList.remove("is-dragover");
			});
		});

		dropBox.addEventListener("drop", function (e) {
			const droppedFiles = e.dataTransfer.files;
			if (droppedFiles && droppedFiles.length) {
				handleFiles(droppedFiles);
			}
		});

		// Expose reset method on wrapper for external calls (e.g. modal)
		wrapper._resetUpload = function () {
			dt = new DataTransfer();
			fileInput.files = dt.files;
			renderFiles();
		};
	}

	/**
	 * Setup modal dialog for editing pending demands.
	 */
	function initEditModal() {
		const modalOverlay = document.getElementById("arte-edit-modal");
		if (!modalOverlay) return;

		const form = modalOverlay.querySelector("form");
		const closeButtons = modalOverlay.querySelectorAll(".arte-modal__close, [data-arte-modal-close]");
		const editButtons = document.querySelectorAll(".arte-btn-edit");

		const inputId = document.getElementById("arte-edit-demand-id");
		const seqBadge = document.getElementById("arte-edit-sequence-badge");
		const inputTitle = document.getElementById("arte-edit-title");
		const inputRequester = document.getElementById("arte-edit-requester");
		const selectLocation = document.getElementById("arte-edit-location");
		const inputContact = document.getElementById("arte-edit-contact");
		const textareaDetails = document.getElementById("arte-edit-details");
		const inputDueDate = document.getElementById("arte-edit-due-date");
		const selectPriority = document.getElementById("arte-edit-priority");
		const selectAuthor = document.getElementById("arte-edit-author");
		const existingAttachmentsWrap = document.getElementById("arte-existing-attachments-container");
		const modalUploadWrapper = document.getElementById("arte-edit-upload-container");

		function openModal() {
			modalOverlay.classList.add("is-active");
			modalOverlay.setAttribute("aria-hidden", "false");
			document.body.style.overflow = "hidden";
		}

		function closeModal() {
			modalOverlay.classList.remove("is-active");
			modalOverlay.setAttribute("aria-hidden", "true");
			document.body.style.overflow = "";

			if (modalUploadWrapper && typeof modalUploadWrapper._resetUpload === "function") {
				modalUploadWrapper._resetUpload();
			}
		}

		closeButtons.forEach(function (btn) {
			btn.addEventListener("click", function (e) {
				e.preventDefault();
				closeModal();
			});
		});

		modalOverlay.addEventListener("click", function (e) {
			if (e.target === modalOverlay) {
				closeModal();
			}
		});

		document.addEventListener("keydown", function (e) {
			if (e.key === "Escape" && modalOverlay.classList.contains("is-active")) {
				closeModal();
			}
		});

		editButtons.forEach(function (btn) {
			btn.addEventListener("click", function () {
				const postDataStr = btn.getAttribute("data-demand");
				if (!postDataStr) return;

				try {
					const data = JSON.parse(postDataStr);

					if (inputId) inputId.value = data.id || "";
					if (seqBadge) seqBadge.textContent = data.sequence || ("#" + data.id);
					if (inputTitle) inputTitle.value = data.title || "";
					if (inputRequester) inputRequester.value = data.requester || "";
					if (selectLocation) selectLocation.value = data.location || "";
					if (inputContact) {
						inputContact.value = formatPhone(data.contact || "");
					}
					if (textareaDetails) {
						textareaDetails.value = data.details || "";
						textareaDetails.dispatchEvent(new Event("input"));
					}
					if (inputDueDate) inputDueDate.value = data.due_date || "";
					if (selectPriority) selectPriority.value = data.priority || "media";
					if (selectAuthor && data.author) {
						selectAuthor.value = data.author;
					}

					// Render existing attachments
					if (existingAttachmentsWrap) {
						existingAttachmentsWrap.innerHTML = "";
						const attachments = data.attachments || [];

						if (attachments.length > 0) {
							const list = document.createElement("div");
							list.className = "arte-existing-attachments";

							attachments.forEach(function (att) {
								const row = document.createElement("div");
								row.className = "arte-existing-attachment-item";

								const link = document.createElement("a");
								link.href = att.url;
								link.target = "_blank";
								link.rel = "noopener noreferrer";
								link.className = "arte-existing-attachment-link";
								link.innerHTML = '<i class="fa-solid fa-paperclip"></i> ' + (att.name || "Arquivo");
								row.appendChild(link);

								const deleteLabel = document.createElement("label");
								deleteLabel.className = "arte-delete-checkbox-label";
								deleteLabel.innerHTML = '<input type="checkbox" name="arte_delete_attachments[]" value="' + att.id + '"> <i class="fa-regular fa-trash-can"></i> Remover anexo';
								row.appendChild(deleteLabel);

								list.appendChild(row);
							});

							existingAttachmentsWrap.appendChild(list);
						} else {
							existingAttachmentsWrap.innerHTML = '<p class="arte-help-text">Nenhum anexo enviado anteriormente.</p>';
						}
					}

					if (modalUploadWrapper && typeof modalUploadWrapper._resetUpload === "function") {
						modalUploadWrapper._resetUpload();
					}

					openModal();
				} catch (err) {
					console.error("Erro ao carregar dados da demanda para edição:", err);
				}
			});
		});
	}

	/**
	 * Setup quick date shortcut pills (+3d, +7d, +15d, next monday).
	 */
	function initDatePills() {
		const pills = document.querySelectorAll(".arte-date-pill");

		pills.forEach(function (pill) {
			pill.addEventListener("click", function (e) {
				e.preventDefault();
				const container = pill.closest(".arte-date-pills");
				let input = null;

				if (container) {
					const targetId = container.getAttribute("data-target");
					if (targetId) {
						input = document.getElementById(targetId) || document.querySelector(targetId);
					}
					if (!input) {
						const field = container.closest(".arte-field");
						if (field) {
							input = field.querySelector('input[type="datetime-local"]');
						}
					}
				}

				if (!input) {
					const targetSelector = pill.getAttribute("data-target");
					if (targetSelector) {
						input = document.querySelector(targetSelector) || document.getElementById(targetSelector);
					}
				}

				if (!input) {
					input = document.getElementById("arte_due_date") || document.getElementById("arte-edit-due-date");
				}

				if (!input) return;

				const now = new Date();
				const targetDate = new Date();
				const daysAttr = pill.getAttribute("data-days");
				const actionAttr = pill.getAttribute("data-action");
				const shortcut = pill.getAttribute("data-shortcut") || "";

				if (daysAttr) {
					targetDate.setDate(now.getDate() + parseInt(daysAttr, 10));
				} else if (actionAttr === "next-monday" || shortcut === "next-monday") {
					const day = now.getDay();
					const daysUntilMonday = day === 0 ? 1 : 8 - day;
					targetDate.setDate(now.getDate() + daysUntilMonday);
				} else if (shortcut === "+3d") {
					targetDate.setDate(now.getDate() + 3);
				} else if (shortcut === "+7d") {
					targetDate.setDate(now.getDate() + 7);
				} else if (shortcut === "+15d") {
					targetDate.setDate(now.getDate() + 15);
				}

				targetDate.setHours(17, 0, 0, 0);

				const year = targetDate.getFullYear();
				const month = String(targetDate.getMonth() + 1).padStart(2, "0");
				const date = String(targetDate.getDate()).padStart(2, "0");
				const hours = String(targetDate.getHours()).padStart(2, "0");
				const minutes = String(targetDate.getMinutes()).padStart(2, "0");

				input.value = year + "-" + month + "-" + date + "T" + hours + ":" + minutes;

				if (container) {
					container.querySelectorAll(".arte-date-pill").forEach(function (p) {
						p.classList.remove("is-active");
					});
					pill.classList.add("is-active");
				}
			});
		});
	}

	/**
	 * Setup modal dialog for quick viewing demands in the pending table.
	 */
	function initQuickViewModal() {
		const modal = document.getElementById("arte-view-modal");
		if (!modal) return;

		const closeButtons = modal.querySelectorAll(".arte-modal__close, [data-arte-modal-close]");
		const viewButtons = document.querySelectorAll(".arte-btn-view, [data-arte-view]");

		function openModal() {
			modal.classList.add("is-active");
			modal.setAttribute("aria-hidden", "false");
			document.body.style.overflow = "hidden";
		}

		function closeModal() {
			modal.classList.remove("is-active");
			modal.setAttribute("aria-hidden", "true");
			document.body.style.overflow = "";
		}

		closeButtons.forEach(function (btn) {
			btn.addEventListener("click", function (e) {
				e.preventDefault();
				closeModal();
			});
		});

		modal.addEventListener("click", function (e) {
			if (e.target === modal) {
				closeModal();
			}
		});

		document.addEventListener("keydown", function (e) {
			if (e.key === "Escape" && modal.classList.contains("is-active")) {
				closeModal();
			}
		});

		viewButtons.forEach(function (btn) {
			btn.addEventListener("click", function (e) {
				e.preventDefault();
				const dataStr = btn.getAttribute("data-arte-view") || btn.getAttribute("data-demand");
				if (!dataStr) return;

				try {
					const data = JSON.parse(dataStr);
					const seq = document.getElementById("arte-view-sequence-badge") || document.getElementById("arte-view-sequence");
					const title = document.getElementById("arte-view-title");
					const requester = document.getElementById("arte-view-requester");
					const location = document.getElementById("arte-view-location");
					const contact = document.getElementById("arte-view-contact");
					const dueDate = document.getElementById("arte-view-due-date");
					const priorityBadge = document.getElementById("arte-view-priority-badge") || document.getElementById("arte-view-priority");
					const description = document.getElementById("arte-view-description") || document.getElementById("arte-view-details");
					const attachmentsContainer = document.getElementById("arte-view-attachments") || document.getElementById("arte-view-attachments-container");
					const attachmentsSection = document.getElementById("arte-view-attachments-section");

					if (seq) seq.textContent = data.sequence || ("#" + data.id);
					if (title) title.textContent = data.title || "-";
					if (requester) requester.textContent = data.requester || "-";
					if (location) location.textContent = data.location || "-";
					if (contact) contact.textContent = data.contact ? formatPhone(data.contact) : "-";
					if (dueDate) {
						if (data.due_date) {
							const parts = data.due_date.split("T");
							if (parts.length === 2) {
								const dParts = parts[0].split("-");
								dueDate.textContent = dParts[2] + "/" + dParts[1] + "/" + dParts[0] + " " + parts[1];
							} else {
								dueDate.textContent = data.due_date;
							}
						} else {
							dueDate.textContent = "Não definido";
						}
					}
					if (priorityBadge) {
						const prioMap = { baixa: "Baixa", media: "Média", alta: "Alta" };
						priorityBadge.textContent = prioMap[data.priority] || data.priority || "-";
						priorityBadge.className = "arte-priority arte-priority-" + (data.priority || "media");
					}
					if (description) description.textContent = data.details || "Nenhum detalhe adicional fornecido.";

					if (attachmentsContainer) {
						attachmentsContainer.innerHTML = "";
						const attachments = data.attachments || [];
						if (attachments.length > 0) {
							if (attachmentsSection) attachmentsSection.style.display = "";
							attachments.forEach(function (att) {
								const row = document.createElement("div");
								row.className = "arte-existing-attachment-item";

								const link = document.createElement("a");
								link.href = att.url;
								link.target = "_blank";
								link.rel = "noopener noreferrer";
								link.className = "arte-existing-attachment-link";
								link.innerHTML = '<i class="fa-solid fa-paperclip"></i> ' + (att.name || "Arquivo");

								row.appendChild(link);
								attachmentsContainer.appendChild(row);
							});
						} else {
							if (attachmentsSection) attachmentsSection.style.display = "none";
						}
					}

					openModal();
				} catch (err) {
					console.error("Erro ao abrir modal de visualização:", err);
				}
			});
		});
	}

	/**
	 * Setup modal dialog for requesting revisions on tracking page.
	 */
	function initRevisionModal() {
		const modal = document.getElementById("arte-revision-modal");
		if (!modal) return;

		const closeButtons = modal.querySelectorAll(".arte-modal__close, [data-arte-modal-close]");
		const revisionButtons = document.querySelectorAll(".arte-btn-revision");
		const inputDemandId = document.getElementById("arte-revision-demand-id");
		const inputNonce = document.getElementById("arte-revision-nonce");
		const badgeSequence = document.getElementById("arte-revision-sequence-badge");
		const spanTitle = document.getElementById("arte-revision-title");

		function openModal() {
			modal.classList.add("is-active");
			modal.setAttribute("aria-hidden", "false");
			document.body.style.overflow = "hidden";
		}

		function closeModal() {
			modal.classList.remove("is-active");
			modal.setAttribute("aria-hidden", "true");
			document.body.style.overflow = "";
		}

		closeButtons.forEach(function (btn) {
			btn.addEventListener("click", function (e) {
				e.preventDefault();
				closeModal();
			});
		});

		modal.addEventListener("click", function (e) {
			if (e.target === modal) {
				closeModal();
			}
		});

		document.addEventListener("keydown", function (e) {
			if (e.key === "Escape" && modal.classList.contains("is-active")) {
				closeModal();
			}
		});

		revisionButtons.forEach(function (btn) {
			btn.addEventListener("click", function (e) {
				e.preventDefault();
				const demandId = btn.getAttribute("data-demand-id");
				const sequence = btn.getAttribute("data-sequence");
				const nonce = btn.getAttribute("data-nonce");
				const demandTitle = btn.getAttribute("data-demand-title");

				if (inputDemandId) inputDemandId.value = demandId || "";
				if (inputNonce) inputNonce.value = nonce || "";
				if (badgeSequence) badgeSequence.textContent = sequence || ("#" + demandId);
				if (spanTitle) spanTitle.textContent = demandTitle ? '"' + demandTitle + '"' : "";

				openModal();
			});
		});
	}

	document.addEventListener("DOMContentLoaded", function () {
		initPhoneMasks();
		initCharacterCounters();

		// Init file uploads
		document.querySelectorAll(".arte-upload-container").forEach(function (wrapper) {
			initFileUpload(wrapper);
		});

		// Init edit modal
		initEditModal();

		// Init quick view modal
		initQuickViewModal();

		// Init revision modal
		initRevisionModal();

		// Init date shortcut pills
		initDatePills();
	});
})();
