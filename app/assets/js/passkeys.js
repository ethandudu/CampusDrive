/*
 * A form with data-passkey="create" or "get" asks the browser for a passkey before it is sent, and puts the
 * answer in its "passkey" field. A form that also has a "code" field is sent as is once the code is filled in.
 */
(() => {
    const decode = value => Uint8Array.from(atob(value.replace(/-/g, '+').replace(/_/g, '/')), char => char.charCodeAt(0));
    const encode = buffer => btoa(String.fromCharCode(...new Uint8Array(buffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    const decodeIds = list => (list || []).map(item => ({...item, id: decode(item.id)}));

    async function ask(form) {
        const options = JSON.parse(form.dataset.options);
        const create = form.dataset.passkey === 'create';
        options.challenge = decode(options.challenge);
        if (create) {
            options.user.id = decode(options.user.id);
            options.excludeCredentials = decodeIds(options.excludeCredentials);
        } else {
            options.allowCredentials = decodeIds(options.allowCredentials);
        }
        const credential = await navigator.credentials[create ? 'create' : 'get']({publicKey: options});
        const answer = credential.response;
        const response = {clientDataJSON: encode(answer.clientDataJSON)};
        if (create) {
            response.attestationObject = encode(answer.attestationObject);
            response.transports = answer.getTransports ? answer.getTransports() : [];
        } else {
            response.authenticatorData = encode(answer.authenticatorData);
            response.signature = encode(answer.signature);
            response.userHandle = answer.userHandle ? encode(answer.userHandle) : null;
        }
        return JSON.stringify({id: credential.id, rawId: encode(credential.rawId), type: credential.type, response});
    }

    document.querySelectorAll('form[data-passkey]').forEach(form => {
        const message = form.querySelector('.passkey-error');
        let busy = false;
        let answered = false;
        form.addEventListener('submit', async event => {
            const button = event.submitter;
            if (answered || (button && button.formNoValidate) || (form.elements.code && form.elements.code.value.trim() !== '')) {
                return;
            }
            event.preventDefault();
            if (busy) {
                return;
            }
            busy = true;
            message.hidden = true;
            try {
                form.elements.passkey.value = await ask(form);
                answered = true;
                form.requestSubmit(button);
            } catch (error) {
                const reasons = {NotAllowedError: 'cancelled', AbortError: 'cancelled', InvalidStateError: 'known'};
                message.textContent = form.dataset[reasons[error.name] || 'unsupported'];
                message.hidden = false;
            }
            busy = false;
        });
    });
})();
