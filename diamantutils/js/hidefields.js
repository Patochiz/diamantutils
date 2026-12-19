/**
 * DiamantUtils : champs des fiches masqués (voir lib/hidefields.lib.php)
 *
 * Lignes de champs = lignes directes des tableaux .border / .tableforfield de la fiche, hors
 * lignes d'objet (#tablelines), tableaux internes (.nobordernopadding) et extrafields
 * (visibilité native de Dolibarr). Un champ est reconnu par le texte de sa première cellule.
 *
 * Configuration : window.diamantutilsHF = {ctx, hidden[], admin, setup, catalog[], url, token, i18n}.
 * Administrateur : catalogue complété avec les libellés nouveaux, bouton « Champs » (mode réglage) ;
 * en mode réglage, les champs masqués restent visibles en grisé et un œil permet de basculer.
 * Champ obligatoire (libellé .fieldrequired) : jamais masqué, pour ne pas bloquer une saisie.
 */
(function () {
	"use strict";

	var cfg = window.diamantutilsHF;
	if (!cfg || !window.jQuery) {
		return;
	}
	var $ = window.jQuery;

	function normalize(text) {
		return String(text || "").replace(/[\s\u00a0]+/g, " ").trim().replace(/[\s:*]+$/, "");
	}

	function labelOf(cell) {
		var clone = cell.cloneNode(true);
		$(clone).find("script, style, .diamantutils-hf-eye").remove();
		return normalize(clone.textContent);
	}

	function fieldRows() {
		var rows = [];
		var scope = $("#id-right .fiche").length ? $("#id-right .fiche") : $("body");
		scope.find("table.border, table.tableforfield").not(".nobordernopadding").each(function () {
			var table = this;
			if ($(table).closest("#tablelines").length) {
				return;
			}
			$(table).children("tbody").children("tr").add($(table).children("tr")).each(function () {
				var tr = this;
				if (/(^|\s)(liste_titre|trextrafields\S*|field_options_\S+)(\s|$)/.test(tr.className) || tr.getAttribute("data-element") === "extrafield") {
					return;
				}
				var cells = $(tr).children("td, th");
				if (cells.length < 2) {
					return;
				}
				var label = labelOf(cells[0]);
				if (label === "" || label.length > (cfg.max || 100)) {
					return;
				}
				var first = $(cells[0]);
				rows.push({
					tr: tr,
					cell: cells[0],
					label: label,
					required: first.hasClass("fieldrequired") || first.find(".fieldrequired").length > 0
				});
			});
		});
		return rows;
	}

	var hidden = {};
	$.each(cfg.hidden || [], function (i, label) {
		hidden[label] = true;
	});

	function apply(row) {
		var isHidden = !!hidden[row.label] && !row.required;
		$(row.tr).toggleClass("diamantutils-hf-hidden", isHidden && !cfg.setup);
		$(row.tr).toggleClass("diamantutils-hf-dim", isHidden && !!cfg.setup);
		if (cfg.setup) {
			var eye = $(row.cell).find(".diamantutils-hf-eye");
			if (row.required) {
				eye.attr("title", cfg.i18n.required).html('<span class="fas fa-lock"></span>');
			} else {
				eye.attr("title", isHidden ? cfg.i18n.show : cfg.i18n.hide)
					.html('<span class="fas ' + (isHidden ? "fa-eye-slash" : "fa-eye") + '"></span>');
			}
		}
	}

	function post(data, done) {
		data.token = cfg.token;
		$.ajax({url: cfg.url, method: "POST", data: data, dataType: "json"})
			.done(function (res) {
				if (res && res.ok) {
					if (done) {
						done(res);
					}
				} else {
					window.alert((res && res.error) || cfg.i18n.error);
				}
			})
			.fail(function (xhr) {
				var msg = cfg.i18n.error;
				if (xhr.responseJSON && xhr.responseJSON.error) {
					msg = xhr.responseJSON.error;
				}
				window.alert(msg);
			});
	}

	var rows = fieldRows();

	if (cfg.setup) {
		$("head").append("<style>.diamantutils-hf-eye{cursor:pointer;margin-right:6px;opacity:.6}.diamantutils-hf-eye:hover{opacity:1}</style>");
		$.each(rows, function (i, row) {
			var eye = $('<span class="diamantutils-hf-eye"></span>');
			$(row.cell).prepend(eye);
			if (!row.required) {
				eye.on("click", function (e) {
					e.preventDefault();
					e.stopPropagation();
					var hide = !hidden[row.label];
					post({action: "toggle", ctx: cfg.ctx, label: row.label, hide: hide ? 1 : 0}, function () {
						if (hide) {
							hidden[row.label] = true;
						} else {
							delete hidden[row.label];
						}
						// Même libellé présent plusieurs fois sur la fiche : toutes les lignes suivent
						$.each(rows, function (j, other) {
							if (other.label === row.label) {
								apply(other);
							}
						});
					});
				});
			}
		});
	}
	$.each(rows, function (i, row) {
		apply(row);
	});

	if (!cfg.admin) {
		return;
	}

	// Catalogue : libellés jamais vus sur cette fiche envoyés une fois
	var known = {};
	$.each(cfg.catalog || [], function (i, label) {
		known[label] = true;
	});
	var fresh = [];
	$.each(rows, function (i, row) {
		if (!known[row.label]) {
			known[row.label] = true;
			fresh.push(row.label);
		}
	});
	if (fresh.length) {
		post({action: "learn", ctx: cfg.ctx, labels: fresh});
	}

	// Bouton du mode réglage (administrateurs)
	var btn = $('<a href="#" class="diamantutils-hf-button"></a>')
		.text(cfg.setup ? cfg.i18n.buttonOn : cfg.i18n.button)
		.attr("title", cfg.setup ? cfg.i18n.buttonOn : cfg.i18n.button)
		.prepend('<span class="fas fa-eye-slash" style="margin-right:5px"></span>');
	btn.on("click", function (e) {
		e.preventDefault();
		post({action: "setup", mode: cfg.setup ? 0 : 1}, function () {
			window.location.reload();
		});
	});
	$("body").append(btn);
})();
