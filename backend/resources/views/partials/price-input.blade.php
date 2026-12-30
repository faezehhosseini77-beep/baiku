{{-- The two browser functions of App\Filament\Support\PriceInput. --}}
<script>
    window.baikuPriceDigits = (value) => String(value ?? '')
        .replace(/[۰-۹]/g, (d) => d.charCodeAt(0) - 0x06F0)
        .replace(/[٠-٩]/g, (d) => d.charCodeAt(0) - 0x0660)
        .replace(/[\s,،٬\u200B-\u200F\u202A-\u202E\u2066-\u2069]/g, '');

    // 1900000 → 1,900,000, with the caret staying after the same digit.
    window.baikuPriceInput = (input) => {
        const digits = window.baikuPriceDigits(input.value);
        if (!/^\d*$/.test(digits)) return; // the form reports it

        const before = window.baikuPriceDigits(input.value.slice(0, input.selectionStart ?? input.value.length)).length;
        const plain = digits.replace(/^0+(?=\d)/, '');
        const text = plain.replace(/\B(?=(\d{3})+$)/g, ',');
        if (text === input.value) return;
        input.value = text;

        let left = Math.max(0, before - (digits.length - plain.length));
        let caret = 0;
        while (left > 0 && caret < text.length) if (text[caret++] !== ',') left--;
        if (document.activeElement === input) input.setSelectionRange(caret, caret);
    };

    // 1900000 → «یک میلیون و نهصد هزار تومان»
    window.baikuPriceWords = (value) => {
        const digits = window.baikuPriceDigits(value).replace(/^0+(?=\d)/, '');
        if (!/^\d{1,12}$/.test(digits)) return '';
        if (digits === '0') return 'صفر تومان';

        const ones = ['', 'یک', 'دو', 'سه', 'چهار', 'پنج', 'شش', 'هفت', 'هشت', 'نه', 'ده', 'یازده', 'دوازده', 'سیزده', 'چهارده', 'پانزده', 'شانزده', 'هفده', 'هجده', 'نوزده'];
        const tens = ['', '', 'بیست', 'سی', 'چهل', 'پنجاه', 'شصت', 'هفتاد', 'هشتاد', 'نود'];
        const hundreds = ['', 'یکصد', 'دویست', 'سیصد', 'چهارصد', 'پانصد', 'ششصد', 'هفتصد', 'هشتصد', 'نهصد'];
        const three = (n) => {
            const rest = n % 100;
            return [hundreds[Math.floor(n / 100)], ...(rest < 20 ? [ones[rest]] : [tens[Math.floor(rest / 10)], ones[rest % 10]])].filter(Boolean).join(' و ');
        };

        const parts = [];
        for (let n = Number(digits), scale = 0; n > 0; n = Math.floor(n / 1000), scale++) {
            if (n % 1000) parts.unshift([three(n % 1000), ['', 'هزار', 'میلیون', 'میلیارد'][scale]].filter(Boolean).join(' '));
        }
        return `${parts.join(' و ')} تومان`;
    };
</script>
