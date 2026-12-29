/** Slider peer review mahasiswa. */
import Alpine from '../support/alpine';

/*
 * Peer review: skala 1–5 per aspek dengan wajah yang berubah — 1–2 cemberut, 3 datar, 4–5 senyum.
 */
// Nilai peer review per level (0 / 50 / 65 / 75 / 90): bentuk mulut & warna wajah
const PEER_MOUTHS = {
    0: 'M13 29 Q20 20 27 29',
    50: 'M13 28 Q20 24 27 28',
    65: 'M13 26 Q20 26 27 26',
    75: 'M13 24 Q20 29 27 24',
    90: 'M12 23 Q20 33 28 23',
};

const PEER_FACES = {
    0: 'fill-bad-tint',
    50: 'fill-bad-tint',
    65: 'fill-warn-tint',
    75: 'fill-ok-tint',
    90: 'fill-ok-tint',
};

Alpine.data('peerSlider', () => ({
    value: 65,
    init() {
        const value = Number(this.$el.dataset.value);
        this.value = value in PEER_MOUTHS ? value : 65;
    },
    change(event) {
        this.value = Number(event.target.value);
    },
    get mouthStyle() {
        return `d: path("${PEER_MOUTHS[this.value]}"); transition: d 0.3s ease-out;`;
    },
    get faceClass() {
        return PEER_FACES[this.value];
    },
}));
