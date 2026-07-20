// Fullscreen control for the Moodle-hosted Super Master Mind iframe.
let button = null;
let frame = null;
let icon = null;

function fullscreenElement() {
    return document.fullscreenElement || document.webkitFullscreenElement || null;
}

function setButtonState() {
    if (!button || !frame) return;
    const active = fullscreenElement() === frame;
    const text = active ? button.dataset.exitFullscreenLabel : button.dataset.fullscreenLabel;
    button.setAttribute('aria-pressed', active ? 'true' : 'false');
    button.setAttribute('aria-label', text);
    button.setAttribute('title', text);
    if (icon) {
        icon.classList.toggle('fa-expand', !active);
        icon.classList.toggle('fa-compress', active);
    }
}

function requestFrameFullscreen() {
    if (frame.requestFullscreen) {
        return frame.requestFullscreen();
    }
    if (frame.webkitRequestFullscreen) {
        return frame.webkitRequestFullscreen();
    }
    return Promise.reject(new Error('Fullscreen is not available in this browser.'));
}

function exitFullscreen() {
    if (document.exitFullscreen) {
        return document.exitFullscreen();
    }
    if (document.webkitExitFullscreen) {
        return document.webkitExitFullscreen();
    }
    return Promise.resolve();
}

function toggleFullscreen() {
    const action = fullscreenElement() === frame ? exitFullscreen() : requestFrameFullscreen();
    Promise.resolve(action).catch(() => {
        button.disabled = true;
    });
}

export const init = () => {
    button = document.querySelector('.supermastermind-fullscreen');
    frame = document.querySelector('.supermastermind-game-frame');
    if (!button || !frame) return;
    icon = button.querySelector('.icon');
    if (!frame.requestFullscreen && !frame.webkitRequestFullscreen) {
        button.disabled = true;
        return;
    }
    button.addEventListener('click', toggleFullscreen);
    document.addEventListener('fullscreenchange', setButtonState);
    document.addEventListener('webkitfullscreenchange', setButtonState);
    setButtonState();
};
