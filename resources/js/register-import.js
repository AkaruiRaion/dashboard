for (const form of document.querySelectorAll('[data-register-import]')) {
    const workbook = form.elements.namedItem('workbook');
    const fileErrors = form.querySelector('[data-upload-file-errors]');
    const errors = form.querySelector('[data-upload-errors]');
    const progressWrapper = form.querySelector('[data-upload-progress]');
    const progress = progressWrapper.querySelector('progress');
    const status = form.querySelector('[data-upload-status]');
    const spinner = form.querySelector('[data-upload-spinner]');
    const percent = form.querySelector('[data-upload-percent]');
    let sending = false;

    function renderMessages(list, messages) {
        list.replaceChildren(...messages.map((message) => {
            const item = document.createElement('li');
            item.textContent = message;
            return item;
        }));
    }

    function showFileErrors(messages) {
        if (fileErrors) {
            renderMessages(fileErrors, messages);
            fileErrors.hidden = messages.length === 0;
            if (messages.length) {
                workbook.setAttribute('aria-invalid', 'true');
            } else {
                workbook.removeAttribute('aria-invalid');
            }
        }
    }

    function showErrors(messages, workbookMessages = []) {
        renderMessages(errors.querySelector('ul'), messages);
        errors.hidden = messages.length === 0;
        showFileErrors(workbookMessages);
        if (workbookMessages.length) {
            workbook.focus();
        } else if (messages.length) {
            errors.focus();
        }
    }

    workbook?.addEventListener('change', () => showFileErrors([]));

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (sending) {
            return;
        }

        const request = new XMLHttpRequest();
        const data = new FormData(form);
        const controls = Array.from(form.elements).filter((control) => !control.disabled);
        const unknownResult = 'Связь прервана или получен неожиданный ответ. Проверьте результат перед повторной загрузкой.';

        function restore() {
            sending = false;
            controls.forEach((control) => { control.disabled = false; });
            progressWrapper.hidden = true;
            status.textContent = '';
        }

        function showActivity(message) {
            progressWrapper.hidden = false;
            progress.hidden = true;
            percent.textContent = '';
            spinner.hidden = false;
            status.textContent = message;
        }

        function handleConnectionError() {
            restore();
            showErrors([unknownResult]);
        }

        if (workbook) {
            request.upload.addEventListener('progress', (event) => {
                if (event.lengthComputable && event.total > 0) {
                    // The upload load event marks the end of transmission.
                    const value = Math.min(100, Math.floor(event.loaded / event.total * 100));
                    progress.value = value;
                    progress.hidden = false;
                    spinner.hidden = true;
                    percent.textContent = `${value}%`;
                }
            });
            request.upload.addEventListener('load', () => {
                showActivity('Файл передан. Обработка на сервере…');
            });
        }

        request.addEventListener('load', () => {
            restore();
            if (request.status === 200 && typeof request.response?.redirect === 'string') {
                window.location.assign(request.response.redirect);
            } else if (request.status === 422 && request.response?.errors) {
                const { workbook: workbookMessages = [], ...otherErrors } = request.response.errors;
                showErrors(
                    Object.values(fileErrors ? otherErrors : request.response.errors).flat(),
                    fileErrors ? workbookMessages : [],
                );
            } else if (request.status === 413 && fileErrors) {
                showErrors([], ['Сервер отклонил загрузку из-за размера файла. Выберите книгу меньшего размера.']);
            } else if ([401, 403, 419].includes(request.status)) {
                showErrors(['Доступ к загрузке утрачен. Обновите страницу и проверьте, что вы вошли с правами администратора.']);
            } else {
                showErrors([unknownResult]);
            }
        });
        request.addEventListener('error', handleConnectionError);
        request.addEventListener('abort', handleConnectionError);
        request.addEventListener('timeout', handleConnectionError);

        sending = true;
        controls.forEach((control) => { control.disabled = true; });
        showErrors([]);
        showActivity(workbook ? 'Передача файла…' : 'Обработка на сервере…');
        try {
            request.open(form.method, form.action);
            request.responseType = 'json';
            request.setRequestHeader('Accept', 'application/json');
            request.send(data);
        } catch {
            handleConnectionError();
        }
    });
}
