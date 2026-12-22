(function ($) {
	"use strict";

	$(".arte-kanban-list").sortable({
		connectWith: ".arte-kanban-list",
		placeholder: "arte-kanban-placeholder",
		forcePlaceholderSize: true,
		start: function (event, ui) {
			ui.item.addClass("arte-card-dragging");
		},
		stop: function (event, ui) {
			ui.item.removeClass("arte-card-dragging");

			const card = ui.item;
			const postId = card.data("post-id");
			const status = card.closest(".arte-kanban-column").data("status");

			card.addClass("arte-card-updating");
			card.append('<div class="arte-card-loading">' + arteKanban.loadingText + '</div>');

			$.post(arteKanban.ajaxUrl, {
				action: "arte_update_status",
				nonce: arteKanban.nonce,
				postId: postId,
				status: status
			}).done(function () {
				card.removeClass("arte-card-updating");
				card.find(".arte-card-loading").remove();
				updateColumnCounters();
			}).fail(function () {
				card.removeClass("arte-card-updating");
				card.find(".arte-card-loading").remove();
				alert(arteKanban.errorText);
				window.location.reload();
			});
		}
	}).disableSelection();

	/**
	 * Kanban Client-side Filtering
	 */
	function updateColumnCounters() {
		$(".arte-kanban-column").each(function () {
			const col = $(this);
			const visibleCount = col.find(".arte-kanban-card:visible").length;
			col.find("header span").text(visibleCount);
		});
	}

	function filterKanban() {
		const searchTerm = ($("#arte-kanban-search").val() || "").trim().toLowerCase();
		const locationFilter = $("#arte-kanban-filter-location").val() || "";
		const priorityFilter = $("#arte-kanban-filter-priority").val() || "";

		$(".arte-kanban-card").each(function () {
			const card = $(this);
			const searchData = (card.attr("data-search") || card.text()).toLowerCase();
			const locationData = card.attr("data-location") || "";
			const priorityData = card.attr("data-priority") || "";

			let matchSearch = !searchTerm || searchData.indexOf(searchTerm) !== -1;
			let matchLocation = !locationFilter || locationData === locationFilter;
			let matchPriority = !priorityFilter || priorityData === priorityFilter;

			if (matchSearch && matchLocation && matchPriority) {
				card.show();
			} else {
				card.hide();
			}
		});

		updateColumnCounters();
	}

	$("#arte-kanban-search").on("input", filterKanban);
	$("#arte-kanban-filter-location").on("change", filterKanban);
	$("#arte-kanban-filter-priority").on("change", filterKanban);

	$("#arte-kanban-reset-filters").on("click", function (e) {
		e.preventDefault();
		$("#arte-kanban-search").val("");
		$("#arte-kanban-filter-location").val("");
		$("#arte-kanban-filter-priority").val("");
		filterKanban();
	});
})(jQuery);
