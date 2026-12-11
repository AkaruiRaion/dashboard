for (const form of document.querySelectorAll('[data-register-import]')) {
    const progressWrapper = form.querySelector('[data-upload-progress]');
    const progress = progressWrapper.querySelector('progress');
    const status = form.querySelector('[data-upload-status]');
    const errors = form.querySelector('[data-upload-errors]');
    let sending = false;

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (sending) {
            return;
        }

        const request = new XMLHttpRequest();
        const data = new FormData(form);
        const controls = Array.from(form.elements).filter((control) => !control.disabled);
        const unknownResult = 'Связь прервана или получен неожиданный ответ. Проверьте результат перед повторной загрузкой.';
        const showErrors = (messages) => {
            errors.replaceChildren(...messages.map((message) => {
                const item = document.createElement('li');
                item.textContent = message;
                return item;
            }));
            errors.hidden = false;
        };
        const restore = () => {
            sending = false;
            controls.forEach((control) => { control.disabled = false; });
            form.removeAttribute('aria-busy');
            progressWrapper.hidden = true;
            status.textContent = '';
        };

        request.upload.addEventListener('progress', (event) => {
            if (event.lengthComputable && event.total > 0) {
                progress.max = event.total;
                progress.value = event.loaded;
                status.textContent = `Передача файла · ${Math.floor(event.loaded / event.total * 100)}%`;
            }
        });
        request.upload.addEventListener('load', () => {
            progress.removeAttribute('value');
            progress.setAttribute('aria-label', 'Обработка на сервере');
            status.textContent = 'Обработка на сервере';
        });
        request.addEventListener('load', () => {
            if (request.status === 200 && typeof request.response?.redirect === 'string') {
                window.location.assign(request.response.redirect);
                return;
            }
            if (request.status === 413) {
                showErrors(['Сервер отклонил загрузку из-за размера файла. Выберите книгу меньшего размера.']);
            } else if (request.status === 422 && request.response?.errors) {
                showErrors(Object.values(request.response.errors).flat());
            } else if (request.status === 419 || request.status === 401 || request.status === 403) {
                showErrors(['Доступ к загрузке утрачен. Обновите страницу и проверьте, что вы вошли с правами администратора.']);
            } else {
                showErrors([unknownResult]);
            }
        });
        request.addEventListener('error', () => showErrors([unknownResult]));
        request.addEventListener('abort', () => showErrors([unknownResult]));
        request.addEventListener('loadend', restore);

        sending = true;
        controls.forEach((control) => { control.disabled = true; });
        form.setAttribute('aria-busy', 'true');
        errors.hidden = true;
        progress.removeAttribute('value');
        progress.setAttribute('aria-label', 'Передача книги');
        progressWrapper.hidden = false;
        status.textContent = 'Передача файла';
        try {
            request.open('POST', form.action);
            request.responseType = 'json';
            request.setRequestHeader('Accept', 'application/json');
            request.send(data);
        } catch {
            restore();
            showErrors([unknownResult]);
        }
    });
}
