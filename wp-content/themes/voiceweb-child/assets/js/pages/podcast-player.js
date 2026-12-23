(function () {
  'use strict';

  const players = document.querySelectorAll('.mm-podcast-player');
  if (!players.length) return;

  const persian = /^fa/i.test(document.documentElement.lang);
  function digits(value) {
    return persian ? value.replace(/[0-9]/g, n => '۰۱۲۳۴۵۶۷۸۹'[n]) : value;
  }

  function clock(seconds) {
    const pad = n => String(Math.floor(n)).padStart(2, '0');
    const hours = Math.floor(seconds / 3600);
    return digits((hours ? hours + ':' : '') + pad(seconds / 60 % 60) + ':' + pad(seconds % 60));
  }

  function fill(range) {
    const percent = Number(range.max) ? 100 * range.value / range.max : 0;
    range.style.setProperty('--played', percent + '%');
  }

  function label(button, value) {
    button.setAttribute('aria-label', value);
    button.title = value;
  }

  // Capture native playback too, including audio in the editor content.
  document.addEventListener('play', event => {
    const active = event.target;
    if (!(active instanceof HTMLAudioElement) || active.paused) return;
    const selector = active.closest('.mm-podcast-player') ? 'audio' : '.mm-podcast-player audio';
    document.querySelectorAll(selector).forEach(other => {
      if (other !== active && !other.paused) other.pause();
    });
  }, true);

  players.forEach(player => {
    const audio = player.querySelector('audio');
    if (!audio || !audio.play) return;

    const controls = player.querySelector('.mm-podcast-player__controls');
    const play = controls.querySelector('[data-play]');
    const mute = controls.querySelector('[data-mute]');
    const speed = controls.querySelector('select');
    const seek = controls.querySelector('.mm-podcast-player__timeline input');
    const volume = controls.querySelector('.mm-podcast-player__options input');
    const elapsed = controls.querySelector('[data-elapsed]');
    const total = controls.querySelector('[data-duration]');
    const error = player.querySelector('.mm-podcast-player__error');
    const estimate = Number(seek.max);

    function updateTime() {
      seek.value = audio.currentTime;
      elapsed.textContent = clock(audio.currentTime);
      seek.setAttribute('aria-valuetext', elapsed.textContent + ' / ' + total.textContent);
      fill(seek);
    }

    function updateDuration() {
      const seconds = Number.isFinite(audio.duration) && audio.duration > 0 ? audio.duration : estimate;
      seek.disabled = !seconds;
      seek.max = Math.ceil(seconds);
      total.textContent = seconds ? clock(seconds) : '--:--';
      updateTime();
    }

    function updatePlay() {
      const playing = !audio.paused && !audio.ended;
      play.classList.toggle('is-playing', playing);
      label(play, playing ? play.dataset.pause : play.dataset.play);
      if (!playing) play.classList.remove('is-waiting');
    }

    function updateVolume() {
      const muted = audio.muted || audio.volume === 0;
      mute.classList.toggle('is-muted', muted);
      label(mute, muted ? mute.dataset.unmute : mute.dataset.mute);
      volume.value = muted ? 0 : Math.round(audio.volume * 100);
      volume.setAttribute('aria-valuetext', digits(volume.value + '%'));
      fill(volume);
    }

    function onError() {
      audio.pause();
      updatePlay();
      error.hidden = false;
    }

    play.addEventListener('click', () => {
      if (!audio.paused) {
        audio.pause();
        return;
      }

      error.hidden = true;
      if (audio.error) audio.load();
      const pending = audio.play();
      if (pending) {
        pending.catch(reason => {
          // A second click or switching episodes can cancel a pending play.
          if (reason.name !== 'AbortError') onError();
        });
      }
    });

    seek.addEventListener('input', () => {
      audio.currentTime = Number(seek.value);
      updateTime();
    });

    speed.addEventListener('change', () => {
      audio.defaultPlaybackRate = Number(speed.value);
      audio.playbackRate = audio.defaultPlaybackRate;
    });

    mute.addEventListener('click', () => {
      if (audio.volume === 0) {
        audio.volume = 1;
        audio.muted = false;
      } else {
        audio.muted = !audio.muted;
      }
    });

    volume.addEventListener('input', () => {
      audio.volume = Number(volume.value) / 100;
      audio.muted = false;
      updateVolume();
    });

    audio.addEventListener('play', updatePlay);
    audio.addEventListener('pause', updatePlay);
    audio.addEventListener('ended', updatePlay);
    audio.addEventListener('waiting', () => play.classList.toggle('is-waiting', !audio.paused));
    audio.addEventListener('playing', () => play.classList.remove('is-waiting'));
    audio.addEventListener('volumechange', updateVolume);
    audio.addEventListener('durationchange', updateDuration);
    audio.addEventListener('timeupdate', updateTime);
    audio.addEventListener('error', onError);

    updateDuration();
    updateVolume();
    updatePlay();
    if (audio.error) onError();
    audio.controls = false;
    audio.hidden = true;
    controls.hidden = false;
  });
})();
