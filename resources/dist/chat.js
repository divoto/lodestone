(() => {
    if (window.lodestoneChat) return;
    window.lodestoneChat = true;

    // Listens on the document, so chats that are added to the page later work too.
    const chatOf = (element) => element.closest?.('[data-lodestone-chat]');

    const add = (parent, tag, name, text = '') => {
        const element = document.createElement(tag);
        element.className = `lodestone-chat__${name}`;
        element.textContent = text;
        return parent.appendChild(element);
    };

    const toggle = (chat, open) => {
        const button = chat.querySelector('.lodestone-chat__toggle');
        chat.querySelector('.lodestone-chat__window').hidden = !open;
        button.setAttribute('aria-expanded', String(open));
        (open ? chat.querySelector('.lodestone-chat__input') : button).focus();
    };

    const ask = async (chat, question) => {
        question = question.trim();
        if (!question || chat.dataset.busy) return;
        chat.dataset.busy = 'true';
        const input = chat.querySelector('.lodestone-chat__input'), send = chat.querySelector('.lodestone-chat__send');
        const messages = chat.querySelector('.lodestone-chat__messages');
        input.value = '';
        send.disabled = true;

        const asked = add(messages, 'div', 'question', question), answer = add(messages, 'div', 'answer');
        add(answer, 'span', 'wait', '…');
        const show = () => { messages.scrollTop += asked.getBoundingClientRect().top - messages.getBoundingClientRect().top - 12; };
        show();

        try {
            const response = await fetch(chat.dataset.lodestoneChat, {
                method: 'POST', body: JSON.stringify({ question }),
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': chat.dataset.token },
            });
            if (!response.ok) throw new Error(chat.getAttribute(`data-error-${response.status}`) ?? '');
            answer.innerHTML = (await response.json()).html; // Made and escaped by the server.
        } catch (error) {
            answer.replaceChildren();
            // Any other error has a message meant for developers.
            const known = [...chat.attributes].some(({ name, value }) => name.startsWith('data-error') && value === error.message);
            add(answer, 'p', 'notice', known ? error.message : chat.dataset.error);
            input.value ||= question;
        } finally {
            delete chat.dataset.busy;
            send.disabled = false;
            show();
        }
    };

    document.addEventListener('submit', (event) => {
        const chat = chatOf(event.target);
        if (!chat || !event.target.matches('.lodestone-chat__form')) return;
        event.preventDefault();
        ask(chat, chat.querySelector('.lodestone-chat__input').value);
    });

    document.addEventListener('click', ({ target }) => {
        const chat = chatOf(target), button = target.closest?.('.lodestone-chat__toggle'), example = target.closest?.('[data-lodestone-example]');
        if (!chat) return;
        if (button) toggle(chat, button.getAttribute('aria-expanded') !== 'true');
        if (example) ask(chat, example.textContent);
    });

    document.addEventListener('keydown', ({ key, target }) => {
        const chat = chatOf(target);
        if (key === 'Escape' && chat?.querySelector('.lodestone-chat__toggle[aria-expanded=true]')) toggle(chat, false);
    });
})();
