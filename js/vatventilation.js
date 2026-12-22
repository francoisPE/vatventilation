document.addEventListener("DOMContentLoaded", function () {
    if (typeof window.VATVentilationData === "undefined") {
        return;
    }

    const data = window.VATVentilationData;
    const linesMap = data.lines || {};
    const ajaxUrl = data.ajaxUrl || "";

    function renderBadge(targetCell, info) {
        const oldBadge = targetCell.querySelector(".vatventilation-badge");
        if (oldBadge) {
            oldBadge.remove();
        }
        if (!info) {
            return;
        }

        const badge = document.createElement("span");
        badge.classList.add("vatventilation-badge");
        badge.style.display = "inline-block";
        badge.style.marginTop = "3px";
        badge.style.marginLeft = "4px";
        badge.style.fontWeight = "bold";

        if (info.status === "match") {
            badge.classList.add("badge", "badge-status4");
            badge.title = "Compte déjà indicé et cohérent avec la TVA (" + info.rate + "%)";
            badge.textContent = "✓ Indice TVA cohérent";
        } else if (info.status === "mismatch") {
            badge.classList.add("badge", "badge-status8");
            badge.title = "Attention : ce compte à 8 chiffres ne correspond pas à l'indice de la TVA " + info.rate + "%";
            badge.textContent = "⚠ Incohérence TVA (attendu : " + info.target + ")";
        } else if (info.status === "active") {
            badge.classList.add("badge", "badge-status4");
            badge.title = "Compte indicé actif (TVA " + info.rate + "%)";
            badge.textContent = "→ " + info.target;
        } else if (info.status === "inactive") {
            badge.classList.add("badge", "badge-status8");
            badge.title = "Compte désactivé : la ventilation indicée sera ignorée";
            badge.textContent = "→ " + info.target + " (inactif)";
        } else {
            badge.classList.add("badge", "badge-status1");
            badge.title = "Sera créé par copie de " + info.parent + " lors de la validation";
            badge.textContent = "→ " + info.target + " (à créer)";
        }

        targetCell.appendChild(badge);
    }

    // Affichage initial à partir des données résolues par le PHP
    const rows = document.querySelectorAll("table.liste tbody tr, table.liste tr.oddeven");
    rows.forEach(function (row) {
        const cells = row.querySelectorAll("td");
        if (cells.length < 5) {
            return;
        }

        const lineId = cells[0].textContent.trim();
        const lineMeta = linesMap[lineId];
        if (!lineMeta) {
            return;
        }

        const targetCell = cells[cells.length - 2];
        renderBadge(targetCell, lineMeta.resolved);
    });

    // Changement manuel dans le menu déroulant -> interrogation directe de la source de vérité PHP
    function handleSelectChange(selectElement) {
        const row = selectElement.closest("tr");
        if (!row || !ajaxUrl) {
            return;
        }
        const cells = row.querySelectorAll("td");
        if (cells.length < 5) {
            return;
        }

        const lineId = cells[0].textContent.trim();
        const lineMeta = linesMap[lineId];
        if (!lineMeta) {
            return;
        }

        const targetCell = cells[cells.length - 2];
        const selectedAccountId = parseInt(selectElement.value, 10) || 0;

        if (selectedAccountId <= 0) {
            renderBadge(targetCell, null);
            return;
        }

        const url = ajaxUrl + "?account_id=" + encodeURIComponent(selectedAccountId) + "&vat_rate=" + encodeURIComponent(lineMeta.rate);
        fetch(url, { credentials: "same-origin" })
            .then(function (response) {
                return response.json();
            })
            .then(function (payload) {
                renderBadge(targetCell, payload.resolved || null);
            })
            .catch(function () {
                renderBadge(targetCell, null);
            });
    }

    document.addEventListener("change", function (e) {
        if (e.target && e.target.matches("table.liste select")) {
            handleSelectChange(e.target);
        }
    });

    if (window.jQuery) {
        window.jQuery(document).on("change select2:select", "table.liste select", function () {
            handleSelectChange(this);
        });
    }
});
