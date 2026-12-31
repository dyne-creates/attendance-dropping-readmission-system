

import Alpine from 'alpinejs';
import Chart from 'chart.js/auto';
import { renderAsync } from 'docx-preview';

window.Alpine = Alpine;
window.Chart = Chart;
window.renderDocxPreview = renderAsync;
window.dispatchEvent(new Event('docx-preview-ready'));

Alpine.data('sidebarNav', () => ({
    viewportWidth: typeof window !== 'undefined' ? window.innerWidth : 1280,
    desktopCollapsed: false,
    tabletExpanded: false,
    mobileOpen: false,
    userMenuOpen: false,
    avatarFailed: false,
    tooltip: {
        show: false,
        text: '',
        top: 0,
        left: 0,
    },

    init() {
        try {
            this.desktopCollapsed = localStorage.getItem('adrs-sidebar-collapsed') === 'true';
        } catch (error) {
            this.desktopCollapsed = false;
        }
        this.viewportWidth = window.innerWidth;
    },

    get isDesktop() {
        return this.viewportWidth >= 1024;
    },

    get isTablet() {
        return this.viewportWidth >= 768 && this.viewportWidth < 1024;
    },

    get isMobile() {
        return this.viewportWidth < 768;
    },

    get isCollapsed() {
        if (this.isMobile) {
            return false;
        }
        if (this.isTablet) {
            return !this.tabletExpanded;
        }
        return this.desktopCollapsed;
    },

    get showBackdrop() {
        return (this.isTablet && this.tabletExpanded) || (this.isMobile && this.mobileOpen);
    },

    toggleDesktopOrTablet() {
        this.userMenuOpen = false;
        this.hideTooltip();

        if (this.isDesktop) {
            this.desktopCollapsed = !this.desktopCollapsed;
            try {
                localStorage.setItem('adrs-sidebar-collapsed', String(this.desktopCollapsed));
            } catch (error) {
                // Ignore storage quota / privacy mode errors.
            }
            return;
        }

        if (this.isTablet) {
            this.tabletExpanded = !this.tabletExpanded;
        }
    },

    openMobileDrawer() {
        this.userMenuOpen = false;
        this.hideTooltip();
        this.mobileOpen = true;
        document.body.style.overflow = 'hidden';

        this.$nextTick(() => {
            const firstFocusable = this.getDrawerFocusable()[0];
            if (firstFocusable) {
                firstFocusable.focus();
            }
        });
    },

    closeMobileDrawer(returnFocus = true) {
        if (!this.mobileOpen) {
            return;
        }

        this.mobileOpen = false;
        this.userMenuOpen = false;
        document.body.style.overflow = '';

        if (returnFocus) {
            this.$nextTick(() => {
                this.$refs.mobileMenuBtn?.focus();
            });
        }
    },

    closeBackdrop() {
        this.userMenuOpen = false;
        this.hideTooltip();

        if (this.isMobile) {
            this.closeMobileDrawer(true);
            return;
        }

        if (this.isTablet) {
            this.tabletExpanded = false;
        }
    },

    handleEscape() {
        this.hideTooltip();

        if (this.userMenuOpen) {
            this.userMenuOpen = false;
            return;
        }

        if (this.isMobile && this.mobileOpen) {
            this.closeMobileDrawer(true);
            return;
        }

        if (this.isTablet && this.tabletExpanded) {
            this.tabletExpanded = false;
        }
    },

    handleNavClick() {
        this.userMenuOpen = false;
        this.hideTooltip();

        if (this.isTablet) {
            this.tabletExpanded = false;
        }

        if (this.isMobile && this.mobileOpen) {
            this.mobileOpen = false;
            document.body.style.overflow = '';
        }
    },

    handleResize() {
        const nextWidth = window.innerWidth;
        const wasMobile = this.isMobile;
        const wasTablet = this.isTablet;

        this.viewportWidth = nextWidth;
        this.hideTooltip();
        this.userMenuOpen = false;

        if (wasMobile && !this.isMobile && this.mobileOpen) {
            this.mobileOpen = false;
            document.body.style.overflow = '';
        }

        if (wasTablet && !this.isTablet && this.tabletExpanded) {
            this.tabletExpanded = false;
        }
    },

    getDrawerFocusable() {
        if (!this.$refs.sidebarPanel) {
            return [];
        }

        return Array.from(
            this.$refs.sidebarPanel.querySelectorAll(
                'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
            )
        ).filter((el) => el.offsetParent !== null);
    },

    trapDrawerFocus(event) {
        if (!this.isMobile || !this.mobileOpen || event.key !== 'Tab') {
            return;
        }

        const focusable = this.getDrawerFocusable();
        if (focusable.length === 0) {
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];

        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    },

    showTooltip(event, label) {
        if (!this.isCollapsed || this.isMobile || !this.$refs.sidebarPanel) {
            return;
        }

        const itemRect = event.currentTarget.getBoundingClientRect();
        const railRect = this.$refs.sidebarPanel.getBoundingClientRect();

        this.tooltip = {
            show: true,
            text: label,
            top: itemRect.top + (itemRect.height / 2),
            left: railRect.right + 8,
        };
    },

    hideTooltip() {
        if (this.tooltip.show) {
            this.tooltip.show = false;
        }
    },
}));

Alpine.data('classListFilePicker', previewUrl => ({
    previewUrl,
    selectedFiles: [],
    fileSelectionError: '',
    previewOpen: false,
    previewLoading: false,
    previewError: '',
    previewFilename: '',
    previewRows: [],
    previewColumns: [],
    previewFileKey: '',
    previewController: null,

    selectFiles(event) {
        const existingKeys = new Set(this.selectedFiles.map(file => this.fileKey(file)));
        const addedFiles = Array.from(event.target.files || [])
            .filter(file => !existingKeys.has(this.fileKey(file)));

        if (this.selectedFiles.length + addedFiles.length > 10) {
            this.fileSelectionError = 'Select no more than 10 workbooks at a time.';
            this.syncFileInput();

            return;
        }

        this.fileSelectionError = '';
        this.selectedFiles = [...this.selectedFiles, ...addedFiles];
        this.syncFileInput();
    },

    syncFileInput() {
        const transfer = new DataTransfer();
        this.selectedFiles.forEach(file => transfer.items.add(file));
        this.$refs.fileInput.files = transfer.files;
    },

    fileKey(file) {
        return [file.name, file.size, file.lastModified].join(':');
    },

    removeFile(index) {
        const [removedFile] = this.selectedFiles.splice(index, 1);
        this.syncFileInput();

        if (removedFile && this.fileKey(removedFile) === this.previewFileKey) {
            this.closePreview();
        }
    },

    formatFileSize(size) {
        return size < 1024 ? `${size} bytes` : `${(size / 1024).toFixed(1)} KB`;
    },

    columnLabel(columnNumber) {
        let label = '';

        while (columnNumber > 0) {
            const remainder = (columnNumber - 1) % 26;
            label = String.fromCharCode(65 + remainder) + label;
            columnNumber = Math.floor((columnNumber - 1) / 26);
        }

        return label;
    },

    async previewFile(file) {
        this.previewController?.abort();

        const controller = new AbortController();
        this.previewController = controller;
        this.previewFileKey = this.fileKey(file);
        this.previewFilename = file.name;
        this.previewRows = [];
        this.previewColumns = [];
        this.previewError = '';
        this.previewOpen = true;
        this.previewLoading = true;

        try {
            const token = this.$refs.fileForm.querySelector('input[name="_token"]')?.value;

            if (!token) {
                throw new Error('The upload form is missing its security token. Refresh the page and try again.');
            }

            const formData = new FormData();
            formData.append('_token', token);
            formData.append('file', file, file.name);

            const response = await fetch(this.previewUrl, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                body: formData,
                signal: controller.signal,
            });
            const result = await response.json();

            if (!response.ok) {
                const validationErrors = Object.values(result.errors || {}).flat();
                throw new Error(validationErrors[0] || result.message || 'The workbook could not be previewed.');
            }

            if (!Array.isArray(result.rows)) {
                throw new Error('The workbook preview response was invalid.');
            }

            this.previewRows = result.rows;
            const columnCount = result.rows.reduce(
                (count, row) => Math.max(count, Array.isArray(row.cells) ? row.cells.length : 0),
                0,
            );
            this.previewColumns = Array.from({ length: columnCount }, (_, index) => this.columnLabel(index + 1));
        } catch (error) {
            if (error.name !== 'AbortError') {
                this.previewError = error instanceof Error
                    ? error.message
                    : 'The workbook could not be previewed. Please try again.';
            }
        } finally {
            if (this.previewController === controller) {
                this.previewController = null;
                this.previewLoading = false;
            }
        }
    },

    closePreview() {
        this.previewController?.abort();
        this.previewController = null;
        this.previewLoading = false;
        this.previewOpen = false;
        this.previewFileKey = '';
    },
}));

Alpine.data('attendanceFilePicker', () => ({
    selectedFiles: [],
    fileSelectionError: '',

    selectFiles(event) {
        const existingKeys = new Set(this.selectedFiles.map(file => this.fileKey(file)));
        const addedFiles = Array.from(event.target.files || [])
            .filter(file => !existingKeys.has(this.fileKey(file)));

        if (this.selectedFiles.length + addedFiles.length > 10) {
            this.fileSelectionError = 'Select no more than 10 attendance files at a time.';
            this.syncFileInput();

            return;
        }

        this.fileSelectionError = '';
        this.selectedFiles = [...this.selectedFiles, ...addedFiles];
        this.syncFileInput();
    },

    syncFileInput() {
        const transfer = new DataTransfer();
        this.selectedFiles.forEach(file => transfer.items.add(file));
        this.$refs.fileInput.files = transfer.files;
    },

    fileKey(file) {
        return [file.name, file.size, file.lastModified].join(':');
    },

    removeFile(index) {
        this.selectedFiles.splice(index, 1);
        this.syncFileInput();
    },

    formatFileSize(size) {
        return size < 1024 ? `${size} bytes` : `${(size / 1024).toFixed(1)} KB`;
    },
}));

Alpine.data('appDialogs', () => ({
    dialogOpen: false,
    dialogType: 'alert',
    dialogVariant: 'primary',
    dialogTitle: 'Notice',
    dialogMessage: '',
    pendingForm: null,
    pendingSubmitter: null,
    pendingAction: null,

    openAppDialog(detail) {
        this.dialogType = detail.type || 'alert';
        this.dialogVariant = detail.variant || 'primary';
        this.dialogTitle = detail.title || (this.dialogType === 'confirm' ? 'Confirm action' : 'Notice');
        this.dialogMessage = detail.message || '';
        this.pendingForm = detail.form || null;
        this.pendingSubmitter = detail.submitter || null;
        this.pendingAction = detail.action || null;
        this.dialogOpen = true;
    },

    closeAppDialog() {
        this.dialogOpen = false;
        this.dialogVariant = 'primary';
        this.pendingForm = null;
        this.pendingSubmitter = null;
        this.pendingAction = null;
    },

    confirmAppDialog() {
        const form = this.pendingForm;
        const submitter = this.pendingSubmitter;
        const action = this.pendingAction;

        this.closeAppDialog();

        if (action) {
            action();
        } else if (form) {
            const confirmationFieldName = form.dataset.confirmField;
            const confirmationField = confirmationFieldName
                ? form.elements.namedItem(confirmationFieldName)
                : null;

            if (confirmationField instanceof HTMLInputElement) {
                confirmationField.value = '1';
            }

            form.dataset.confirmed = 'true';
            form.requestSubmit(submitter || undefined);
        }
    },
}));

document.addEventListener('submit', event => {
    const form = event.target;

    if (!(form instanceof HTMLFormElement)) {
        return;
    }

    if (form.dataset.confirmed === 'true') {
        delete form.dataset.confirmed;
        return;
    }

    const submitter = event.submitter;
    const message = submitter?.dataset.confirm || form.dataset.confirm;

    if (!message) {
        return;
    }

    const explicitVariant = submitter?.dataset.confirmVariant || form.dataset.confirmVariant;
    const inferredDanger = /\b(delete|remove|archive|not excused|reject|permanent drop|drop)\b/i.test(message);
    const variant = explicitVariant || (inferredDanger ? 'danger' : 'primary');

    event.preventDefault();
    window.dispatchEvent(new CustomEvent('app-dialog', {
        detail: {
            type: 'confirm',
            variant,
            message,
            form,
            submitter,
        },
    }));
}, true);

window.showAppAlert = (message, title = 'Notice') => {
    window.dispatchEvent(new CustomEvent('app-dialog', {
        detail: { type: 'alert', message, title },
    }));
};

window.showAppConfirm = (message, action, title = 'Confirm action', variant = 'primary') => {
    window.dispatchEvent(new CustomEvent('app-dialog', {
        detail: { type: 'confirm', variant, message, action, title },
    }));
};

Alpine.start();
