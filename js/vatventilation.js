document.addEventListener("DOMContentLoaded", function () {
    if (typeof window.VATVentilationData === "undefined") {
        return;
    }

    const data = window.VATVentilationData;
    const linesMap = data.lines || {};
    const excludedSet = new Set(data.excluded || []);
    const activeSet = new Set(data.active || []);
    const inactiveSet = new Set(data.inactive || []);

    const sortedRoots = [...(data.roots || [])].sort((a, b) => b.length - a.length);
    const escapedRoots = sortedRoots.map(r => r.replace(/[.*+?^${}()|[\]\\]/g, "\\$&"));
    const accountRegex = escapedRoots.length > 0
        ? new RegExp("^\\s*(?:×\\s*)?((?:" + escapedRoots.join("|") + ")[0-9]{0,5})(?:\\s|-|$)")
        : null;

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

        if (info.status === "active") {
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

    function resolveFromCell(targetCell, lineMeta) {
        if (!targetCell || !lineMeta || !accountRegex) {
            return null;
        }

        let optText = "";
        const selectEl = targetCell.querySelector("select");
        const select2El = targetCell.querySelector(".select2-selection__rendered");

        if (selectEl && selectEl.selectedIndex >= 0 && selectEl.options[selectEl.selectedIndex]) {
            optText = selectEl.options[selectEl.selectedIndex].text.trim();
        } else if (select2El) {
            optText = select2El.textContent.trim();
        }

        const match = optText.match(accountRegex);
        if (!match) {
            return null;
        }

        const baseAccount = match[1];
        const indice = (data.vatMap || {})[lineMeta.rate];
        if (!indice) {
            return null;
        }

        const padLen = Math.max(baseAccount.length, 8 - indice.length);
        const targetAccount = baseAccount.padEnd(padLen, "0") + indice;

        if (excludedSet.has(targetAccount)) {
            return null;
        }

        let status = "create";
        if (activeSet.has(targetAccount)) {
            status = "active";
        } else if (inactiveSet.has(targetAccount)) {
            status = "inactive";
        }

        return {
            parent: baseAccount,
            target: targetAccount,
            status: status,
            rate: lineMeta.rateText
        };
    }

    // 1. Affichage initial sur toutes les lignes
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
        const initialInfo = lineMeta.resolved || resolveFromCell(targetCell, lineMeta);
        renderBadge(targetCell, initialInfo);
    });

    // 2. Écoute déléguée sur tout changement de menu déroulant (natif + Select2 AJAX)
    function handleSelectChange(selectElement) {
        const row = selectElement.closest("tr");
        if (!row) {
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
        // Laisser Select2 mettre à jour son texte rendu avant de recalculer
        setTimeout(function () {
            const updatedInfo = resolveFromCell(targetCell, lineMeta);
            renderBadge(targetCell, updatedInfo);
        }, 30);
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
