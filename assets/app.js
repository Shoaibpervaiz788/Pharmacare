function syncThemeToggle(button, theme) {
    const darkMode = theme === 'dark';
    button.setAttribute('aria-pressed', String(darkMode));
    button.setAttribute('aria-label', 'Switch to ' + (darkMode ? 'light' : 'dark') + ' theme');
    const label = button.querySelector('[data-theme-label]');
    if (label) {
        label.textContent = darkMode ? 'Light mode' : 'Dark mode';
    }
}

const themeToggle = document.querySelector('[data-theme-toggle]');
if (themeToggle) {
    syncThemeToggle(themeToggle, document.documentElement.dataset.theme || 'light');
    themeToggle.addEventListener('click', function () {
        const nextTheme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
        document.documentElement.dataset.theme = nextTheme;
        syncThemeToggle(themeToggle, nextTheme);
        try {
            localStorage.setItem('pharmacare-theme', nextTheme);
        } catch (error) {
            console.warn('PharmaCare could not save the theme preference.', error);
        }
    });
}

function updatePosTotals() {
    const form = document.querySelector('[data-pos-form]');
    if (!form) {
        return;
    }

    let subtotal = 0;
    form.querySelectorAll('[data-pos-line]').forEach(function (row) {
        const medicine = row.querySelector('.pos-medicine-select');
        const quantityInput = row.querySelector('[name="quantity[]"]');
        const quantity = Math.max(0, Number.parseInt(quantityInput.value, 10) || 0);
        const price = Number(medicine.selectedOptions[0]?.dataset.price || 0);
        const lineTotal = price * quantity;
        const lineTotalElement = row.querySelector('[data-line-total]');

        subtotal += lineTotal;
        if (lineTotalElement) {
            lineTotalElement.textContent = formatMoney(lineTotal, form.dataset.currency);
        }
    });

    const discount = Math.max(0, Number(form.querySelector('[name="discount"]').value) || 0);
    const currency = form.dataset.currency || 'PKR';
    const taxRate = Math.max(0, Number(form.dataset.taxRate) || 0);
    const taxableAmount = Math.max(0, subtotal - discount);
    const tax = Math.round(taxableAmount * taxRate) / 100;
    form.querySelector('[data-subtotal]').textContent = formatMoney(subtotal, currency);
    form.querySelector('[data-discount-total]').textContent = formatMoney(discount, currency);
    form.querySelector('[data-tax-total]').textContent = formatMoney(tax, currency);
    form.querySelector('[data-grand-total]').textContent = formatMoney(taxableAmount + tax, currency);
}

function formatMoney(value, currency) {
    return (currency || 'PKR') + ' ' + value.toLocaleString(undefined, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });
}

function closeSidebar() {
    document.body.classList.remove('sidebar-open');
    const toggle = document.querySelector('[data-sidebar-toggle]');
    if (toggle) {
        toggle.setAttribute('aria-expanded', 'false');
    }
}

document.addEventListener('click', function (event) {
    if (!(event.target instanceof Element)) {
        return;
    }

    const sidebarToggle = event.target.closest('[data-sidebar-toggle]');
    if (sidebarToggle) {
        const isOpen = document.body.classList.toggle('sidebar-open');
        sidebarToggle.setAttribute('aria-expanded', String(isOpen));
        if (isOpen) {
            document.querySelector('#app-sidebar nav a')?.focus();
        }
        return;
    }

    if (event.target.closest('[data-sidebar-close], #app-sidebar nav a')) {
        closeSidebar();
    }

    const addButton = event.target.closest('[data-add-row]');
    if (addButton) {
        const table = document.querySelector(addButton.dataset.addRow);
        const template = document.querySelector(addButton.dataset.template);
        if (table && template) {
            table.querySelector('tbody').appendChild(template.content.cloneNode(true));
        }
    }

    const removeButton = event.target.closest('[data-remove-row]');
    if (removeButton) {
        const rows = document.querySelectorAll(removeButton.dataset.removeRow);
        if (rows.length > 1) {
            removeButton.closest('tr').remove();
        }
    }

    updatePosTotals();
});

document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && document.body.classList.contains('sidebar-open')) {
        closeSidebar();
        document.querySelector('[data-sidebar-toggle]')?.focus();
    }
});

document.addEventListener('input', function (event) {
    if (!(event.target instanceof HTMLInputElement)) {
        return;
    }

    if (event.target.matches('[data-medicine-search]')) {
        const term = event.target.value.trim().toLocaleLowerCase();
        document.querySelectorAll('.pos-medicine-select option').forEach(function (option) {
            option.hidden = Boolean(term) &&
                !option.textContent.toLocaleLowerCase().includes(term) &&
                !(option.dataset.barcode || '').toLocaleLowerCase().includes(term);
        });
    }

    updatePosTotals();
});

document.addEventListener('change', updatePosTotals);

document.addEventListener('keydown', function (event) {
    if (!(event.target instanceof HTMLInputElement) ||
        !event.target.matches('[data-medicine-search]') ||
        event.key !== 'Enter') {
        return;
    }

    const barcode = event.target.value.trim().toLocaleLowerCase();
    const option = Array.from(document.querySelectorAll('.pos-medicine-select option'))
        .find(function (candidate) {
            return candidate.dataset.barcode &&
                candidate.dataset.barcode.toLocaleLowerCase() === barcode;
        });
    if (!option) {
        return;
    }

    event.preventDefault();
    const select = Array.from(document.querySelectorAll('.pos-medicine-select'))
        .find(function (candidate) {
            return candidate.value === '';
        });
    if (select) {
        select.value = option.value;
        select.dispatchEvent(new Event('change', { bubbles: true }));
        event.target.value = '';
        event.target.dispatchEvent(new Event('input', { bubbles: true }));
    }
});

document.querySelectorAll('[data-google-signin]').forEach(function (link) {
    link.addEventListener('click', function (event) {
        const remember = document.querySelector('[data-remember-me]');
        if (!remember || !remember.checked) {
            return;
        }
        event.preventDefault();
        window.location.href = link.getAttribute('href') + '?remember=1';
    });
});
