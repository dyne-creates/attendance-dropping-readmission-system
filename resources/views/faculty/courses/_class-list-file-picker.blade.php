<div>
    <label for="{{ $inputId }}" class="field-label">Blackboard class lists (.xlsx)</label>
    <input id="{{ $inputId }}" x-ref="fileInput" name="files[]" type="file" accept=".xlsx" multiple
           required class="field mt-1" @change="selectFiles($event)">
    <p class="mt-1 text-xs muted">Select up to 10 workbooks. Preview or remove each file before importing.</p>

    <p x-show="fileSelectionError" x-cloak x-text="fileSelectionError"
       class="field-error mt-2" role="alert"></p>

    <div x-show="selectedFiles.length > 0" x-cloak class="mt-3 space-y-2" aria-live="polite">
        <h3 class="text-sm font-medium">Selected workbooks</h3>
        <ul class="space-y-2">
            <template x-for="(file, index) in selectedFiles" :key="fileKey(file)">
                <li class="flex flex-col gap-3 rounded-lg border border-gray-200 p-3 dark:border-gray-700 sm:flex-row sm:items-center sm:justify-between">
                    <div class="min-w-0">
                        <p class="break-all text-sm font-medium" x-text="file.name"></p>
                        <p class="mt-1 text-xs muted" x-text="formatFileSize(file.size)"></p>
                    </div>
                    <div class="flex shrink-0 gap-2">
                        <button type="button" class="btn btn-secondary btn-sm"
                                @click="previewFile(file)">Preview</button>
                        <button type="button" class="btn btn-ghost btn-sm"
                                :aria-label="`Remove ${file.name} from selected workbooks`"
                                @click="removeFile(index)">Remove</button>
                    </div>
                </li>
            </template>
        </ul>
    </div>

    <div x-show="previewOpen" x-cloak
         class="fixed inset-0 z-[70] flex items-center justify-center bg-black/80 p-3 sm:p-5"
         role="presentation">
        <button type="button" class="absolute inset-0 cursor-default"
                aria-label="Close workbook preview" @click="closePreview()"></button>
        <section class="relative flex max-h-[92vh] w-full max-w-7xl flex-col overflow-hidden rounded-xl border border-gray-200 bg-white shadow-2xl dark:border-gray-700 dark:bg-gray-900"
                 role="dialog" aria-modal="true" aria-labelledby="{{ $inputId }}-preview-title">
            <div class="flex shrink-0 items-center justify-between gap-4 border-b border-gray-200 p-4 dark:border-gray-700">
                <div class="min-w-0">
                    <h2 id="{{ $inputId }}-preview-title" class="font-semibold">Workbook preview</h2>
                    <p class="mt-1 break-all text-xs muted" x-text="previewFilename"></p>
                </div>
                <button type="button" class="btn btn-secondary btn-sm" @click="closePreview()">Close</button>
            </div>

            <p x-show="previewLoading" x-cloak class="p-5 text-sm muted" role="status">Loading workbook preview…</p>
            <p x-show="previewError" x-cloak x-text="previewError" class="alert alert-warning m-4" role="alert"></p>

            <div x-show="!previewLoading && !previewError && previewRows.length > 0"
                 class="min-h-0 flex-1 overflow-auto">
                <table class="min-w-full border-collapse text-left text-xs">
                    <thead class="sticky top-0 z-10 bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200">
                        <tr>
                            <th scope="col" class="sticky left-0 border-b border-r border-gray-200 bg-gray-100 px-3 py-2 dark:border-gray-700 dark:bg-gray-800">Row</th>
                            <template x-for="column in previewColumns" :key="column">
                                <th scope="col" class="min-w-28 border-b border-gray-200 px-3 py-2 dark:border-gray-700"
                                    x-text="column"></th>
                            </template>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="row in previewRows" :key="row.number">
                            <tr class="odd:bg-white even:bg-gray-50 dark:odd:bg-gray-900 dark:even:bg-gray-800">
                                <th scope="row" class="sticky left-0 border-r border-gray-200 bg-inherit px-3 py-2 text-left font-medium dark:border-gray-700"
                                    x-text="row.number"></th>
                                <template x-for="(column, index) in previewColumns" :key="column">
                                    <td class="max-w-sm min-w-28 whitespace-pre-wrap break-words border-b border-gray-100 px-3 py-2 align-top dark:border-gray-700"
                                        x-text="row.cells[index] ?? ''"></td>
                                </template>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <p x-show="!previewLoading && !previewError && previewRows.length === 0"
               class="p-5 text-sm muted">This workbook has no worksheet rows to preview.</p>
        </section>
    </div>
</div>
