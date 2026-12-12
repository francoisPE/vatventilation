document.addEventListener("DOMContentLoaded", function () {
    const chkAll = document.getElementById("chk-all-accounts");
    const parentBoxes = document.querySelectorAll(".chk-parent");
    const childBoxes = document.querySelectorAll(".chk-child");

    function refreshParentState(parentCode) {
        const pBox = document.querySelector('.chk-parent[data-parent="' + parentCode + '"]');
        const cBoxes = document.querySelectorAll('.chk-child[data-child-of="' + parentCode + '"]');
        if (!pBox || cBoxes.length === 0) {
            return;
        }

        const checkedCount = Array.from(cBoxes).filter(c => c.checked).length;
        pBox.checked = checkedCount > 0;
        pBox.indeterminate = (checkedCount > 0 && checkedCount < cBoxes.length);
    }

    // 1. Clic sur "Inclure" (tout cocher / tout décocher)
    if (chkAll) {
        chkAll.addEventListener("change", function () {
            const state = this.checked;
            parentBoxes.forEach(function (p) {
                p.checked = state;
                p.indeterminate = false;
            });
            childBoxes.forEach(function (c) {
                c.checked = state;
            });
        });
    }

    // 2. Clic sur un compte père => coche/décoche tous ses sous-comptes
    parentBoxes.forEach(function (pBox) {
        const pCode = pBox.dataset.parent;
        refreshParentState(pCode);

        pBox.addEventListener("change", function () {
            const state = this.checked;
            this.indeterminate = false;
            document.querySelectorAll('.chk-child[data-child-of="' + pCode + '"]').forEach(function (cBox) {
                cBox.checked = state;
            });
        });
    });

    // 3. Clic sur un sous-compte => met à jour l'état de son compte père
    childBoxes.forEach(function (cBox) {
        cBox.addEventListener("change", function () {
            refreshParentState(this.dataset.childOf);
        });
    });
});
