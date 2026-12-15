{{--
    Passive reference DIM hint for Pack and Manual Ship, recomputed in the browser
    as the scale or dimensions change. Mirrors App\Support\DimensionalWeight::passiveHint(),
    which renders the first paint; keep the two in step. The page decides whether
    the chosen box is flat-rate and skips the hint itself. Safe to include more than once.
--}}
<script>
    if (typeof window.DimensionalWeightHint === 'undefined') {
        window.DimensionalWeightHint = (function () {
            const DIVISOR = @js(\App\Support\DimensionalWeight::STANDARD_DIVISOR);
            const USPS_THRESHOLD_CUBIC_INCHES = @js(\App\Support\DimensionalWeight::USPS_THRESHOLD_CUBIC_INCHES);

            function positive(value) {
                const number = parseFloat(value);

                return Number.isFinite(number) && number > 0 ? number : null;
            }

            /**
             * @returns {string|null} e.g. `DIM 4 lb (÷139, not USPS)`, or null when the
             *     ÷139 DIM weight does not exceed the whole-pound rounded actual weight.
             */
            function hint(length, width, height, weight) {
                const l = positive(length);
                const w = positive(width);
                const h = positive(height);
                const actual = positive(weight);

                if (l === null || w === null || h === null || actual === null) {
                    return null;
                }

                const cubicInches = Math.ceil(l) * Math.ceil(w) * Math.ceil(h);
                const dimWeight = Math.ceil(cubicInches / DIVISOR);

                if (dimWeight <= Math.ceil(actual)) {
                    return null;
                }

                const notUsps = cubicInches > USPS_THRESHOLD_CUBIC_INCHES ? '' : ', not USPS';

                return `DIM ${dimWeight} lb (÷${DIVISOR}${notUsps})`;
            }

            return { hint };
        })();
    }
</script>
