(() => {
    "use strict";
    const printButton = document.getElementById('cv-print-roster');
    if (printButton) printButton.addEventListener('click', () => window.print());
    const search = document.getElementById("convivia-arrival-search");
    const filter = document.getElementById("convivia-arrival-filter");
    const count = document.getElementById("convivia-arrival-count");
    if (!search || !filter || !count) return;
    const rows = Array.from(document.querySelectorAll(".convivia-arrival"));
    const normalize = (value) => value.normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase().trim();
    const apply = () => {
        const query = normalize(search.value);
        let visible = 0;
        for (const row of rows) {
            const matches = normalize(row.dataset.search || "").includes(query);
            const selected = filter.value;
            const status = selected === "all" || row.dataset.state === selected || (selected === 'waiting' && row.dataset.state === 'partial') ||
                (selected === "review" && row.dataset.review === "1");
            row.hidden = !(matches && status);
            if (!row.hidden) visible++;
        }
        count.textContent = visible + " of " + rows.length + " registrations shown";
    };
    search.addEventListener("input", apply);
    filter.addEventListener("change", apply);
    apply();
    // A highlighted row from the previous action helps operators find it quickly.
    if (/^#convivia-arrival-\d+$/.test(window.location.hash)) {
        const target = document.getElementById(window.location.hash.slice(1));
        if (target) target.classList.add("convivia-arrival-recent");
    }
})();
