<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }}</title>
    <style>
        /* The QZ Tray path drops pale hairlines and text (#ccc rules, #888 scan code). Keep every line and text color dark. */
        @page { size: 4in 6in; margin: 0; }
        * { box-sizing: border-box; }
        body { font-family: sans-serif; font-size: 10pt; margin: 0; color: #111; }

        .slip {
            width: 4in;
            padding: 0.12in 0.14in;
            page-break-after: always;
        }
        .slip:last-child { page-break-after: avoid; }

        .rule { border-bottom: 1px solid #333; padding-bottom: 0.06in; margin-bottom: 0.06in; }

        /* Row 1: Logo | Return address */
        .row-header { display: flex; gap: 0.1in; align-items: flex-start; }
        .logo-cell { flex: 0 0 45%; }
        /* The image is a background, declared once per logo below: an <img> would repeat the base64 on every slip. */
        .logo { width: 100%; height: 0.45in; background-repeat: no-repeat; background-size: contain; background-position: left top; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .return-address-cell { flex: 1; font-size: 7.5pt; line-height: 1.3; text-align: right; color: #000; }
        .return-address-cell .co { font-weight: bold; }

        /* Row 2: Order number (large) + barcode | Tote */
        .row-order { display: flex; gap: 0.1in; align-items: center; }
        .order-cell { flex: 1; min-width: 0; }
        .order-label { font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.4px; }
        .order-line { display: flex; flex-wrap: wrap; align-items: baseline; column-gap: 0.1in; }
        .order-number { font-weight: bold; line-height: 1.05; overflow-wrap: anywhere; }
        .order-date { font-size: 10pt; white-space: nowrap; }
        .order-number.size-lg { font-size: 24pt; }
        .order-number.size-md { font-size: 17pt; }
        .order-number.size-sm { font-size: 13pt; }
        .barcode-wrap { margin-top: 3px; }
        .barcode-wrap svg { display: block; width: auto; max-width: 100%; height: 30px; }
        .tote-cell { flex: 0 0 auto; text-align: center; }
        .tote-label { font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.4px; margin-bottom: 1px; }
        .tote-code { font-size: 20pt; font-weight: bold; border: 2px solid #111; display: inline-block; padding: 0 6px; line-height: 1.2; }

        /* Row 3: Ship-to */
        .ship-to { font-size: 9pt; line-height: 1.3; }
        .ship-to .name { font-size: 10.5pt; font-weight: bold; }

        /* Row 4: Items table */
        .items-table { width: 100%; border-collapse: collapse; font-size: 8.5pt; table-layout: fixed; }
        .items-table th { text-align: left; border-bottom: 1.5px solid #111; padding: 2px 3px; font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.3px; }
        .items-table td { padding: 2px 3px; vertical-align: top; overflow-wrap: anywhere; line-height: 1.25; }
        .items-table .qty { width: 0.4in; text-align: center; font-weight: bold; }
        .items-table .sku { width: 1in; }
        .items-table td.sku { font-family: monospace; font-size: 8pt; }
        /* A body row, not a <tfoot>: Chrome repeats a tfoot on every page an overflowing slip spills onto. */
        .items-table .total td { border-top: 1.5px solid #111; font-size: 8pt; }

        /* Row 5: Footer (custom message / return instructions) */
        .row-footer { margin-top: 0.06in; padding-top: 0.05in; border-top: 1px solid #333; font-size: 7.5pt; line-height: 1.3; }
        .row-footer .footer-label { font-weight: bold; }
        .row-footer .footer-block + .footer-block { margin-top: 0.04in; }

        .actions { padding: 0.5cm; display: flex; gap: 0.5em; align-items: center; flex-wrap: wrap; }
        .mark-status { font-size: 9pt; }
        .mark-status.error { color: #b91c1c; }
        @media print { .actions { display: none; } }
    </style>
    @php
        $logoClasses = [];

        $timezone = \App\Models\Location::timezone();

        foreach ($slips as $slip) {
            if (! empty($slip->logoDataUri) && ! isset($logoClasses[$slip->logoDataUri])) {
                $logoClasses[$slip->logoDataUri] = 'logo-'.count($logoClasses);
            }
        }
    @endphp
    @if ($logoClasses)
    <style>
        @foreach ($logoClasses as $logoDataUri => $logoClass)
        .{{ $logoClass }} { background-image: url("{{ $logoDataUri }}"); }
        @endforeach
    </style>
    @endif
</head>
<body>
    @if(request()->boolean('print'))
    <script>window.addEventListener('load', () => window.print());</script>
    @endif
    <div class="actions">
        <button onclick="window.print()">Print</button>
        @if ($receipt)
            {{-- Records exactly what this page drew. If the items have changed since, the Shipment stays out of date. --}}
            <button type="button" id="mark-printed">Mark as printed</button>
            <span id="mark-status" class="mark-status" role="status"></span>
        @endif
        <a href="javascript:history.back()">Back</a>
    </div>
    @if ($receipt)
    <script>
        document.getElementById('mark-printed').addEventListener('click', async (event) => {
            const button = event.currentTarget;
            const status = document.getElementById('mark-status');
            button.disabled = true;
            status.className = 'mark-status';
            status.textContent = 'Recording…';

            try {
                const response = await fetch(@json(route('pack-slips.printed')), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    },
                    body: JSON.stringify({ receipt: @json($receipt) }),
                });
                const body = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(body.error || body.message || `HTTP ${response.status}`);
                }

                status.textContent = (body.recorded === 1 ? 'Recorded 1 pack slip as printed.' : `Recorded ${body.recorded} pack slips as printed.`)
                    + (body.skipped > 0 ? ` ${body.skipped} skipped: shipped, removed, or already recorded by a newer print.` : '');
            } catch (error) {
                button.disabled = false;
                status.className = 'mark-status error';
                console.error('Pack slip print not recorded:', error);
                status.textContent = 'Not recorded. Print the slips again to try again.';
            }
        });
    </script>
    @endif

    @foreach ($slips as $slip)
    @php
        $client = $slip->client;
        $shipment = $slip->shipment;
        $orderNumber = $shipment->shipment_reference ?: (string) $shipment->id;
        $orderSize = match (true) {
            mb_strlen($orderNumber) <= 10 => 'size-lg',
            mb_strlen($orderNumber) <= 15 => 'size-md',
            default => 'size-sm',
        };
        $showCountry = $shipment->country && strcasecmp($shipment->country, $defaultLocation?->country ?? 'US') !== 0;
        $units = $shipment->shipmentItems->sum('quantity');
        // When the customer placed the order; a source that does not say falls back to when PolyBag imported it.
        $orderDate = ($shipment->ordered_at ?? $shipment->created_at)?->setTimezone($timezone)->format('M j, Y');
    @endphp
    <div class="slip">
        {{-- Row 1: Logo | Return address --}}
        <div class="row-header rule">
            <div class="logo-cell">
                @if (!empty($slip->logoDataUri))
                    <div class="logo {{ $logoClasses[$slip->logoDataUri] }}" role="img" aria-label="Logo"></div>
                @endif
            </div>
            <div class="return-address-cell">
                @if ($client?->hasReturnAddress())
                    @php $displayName = $client->return_company ?: ($client->company_name ?: $client->name); @endphp
                    <span class="co">{{ $displayName }}</span><br>
                    @if ($client->return_name)
                        {{ $client->return_name }}<br>
                    @endif
                    {{ $client->return_address1 }}@if ($client->return_address2), {{ $client->return_address2 }}@endif<br>
                    {{ $client->return_city }}, {{ $client->return_state_or_province }} {{ $client->return_postal_code }}
                @elseif ($client?->company_name || $client?->name)
                    <span class="co">{{ $client->company_name ?: $client->name }}</span>
                @elseif ($defaultLocation)
                    @if ($defaultLocation->company)
                        <span class="co">{{ $defaultLocation->company }}</span><br>
                    @elseif ($defaultLocation->first_name || $defaultLocation->last_name)
                        <span class="co">{{ trim(($defaultLocation->first_name ?? '').' '.($defaultLocation->last_name ?? '')) }}</span><br>
                    @endif
                    {{ $defaultLocation->address1 }}@if ($defaultLocation->address2), {{ $defaultLocation->address2 }}@endif<br>
                    {{ $defaultLocation->city }}, {{ $defaultLocation->state_or_province }} {{ $defaultLocation->postal_code }}
                @endif
            </div>
        </div>

        {{-- Row 2: Order number + barcode | Tote. The tote only exists for a slip printed from a pick batch. --}}
        <div class="row-order rule">
            <div class="order-cell">
                <div class="order-label">Order</div>
                <div class="order-line">
                    <div class="order-number {{ $orderSize }}">{{ $orderNumber }}</div>
                    @if ($orderDate)
                    <div class="order-date">{{ $orderDate }}</div>
                    @endif
                </div>
                {{-- The PolyBag code, not the order reference: a reference is only unique within one connection (ADR-0007). The packer scans it, so it is not printed as text. --}}
                <div class="barcode-wrap">
                    {!! $generator->getBarcode($slip->scanCode, \Picqer\Barcode\BarcodeGeneratorSVG::TYPE_CODE_128, 2, 30) !!}
                </div>
            </div>
            @if ($slip->toteCode !== null)
            <div class="tote-cell">
                <div class="tote-label">Tote</div>
                <div class="tote-code">{{ $slip->toteCode }}</div>
            </div>
            @endif
        </div>

        {{-- Row 3: Ship-to address --}}
        <div class="ship-to rule">
            <div class="name">{{ trim(($shipment->first_name ?? '').' '.($shipment->last_name ?? '')) }}</div>
            @if ($shipment->company)
                <div>{{ $shipment->company }}</div>
            @endif
            <div>{{ $shipment->address1 }}@if ($shipment->address2), {{ $shipment->address2 }}@endif</div>
            <div>{{ $shipment->city }}, {{ $shipment->state_or_province }} {{ $shipment->postal_code }}@if ($showCountry) {{ $shipment->country }}@endif</div>
        </div>

        {{-- Row 4: Items table --}}
        <table class="items-table">
            <thead>
                <tr>
                    <th class="qty">Qty</th>
                    <th class="sku">SKU</th>
                    <th>Item</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($shipment->shipmentItems as $item)
                <tr>
                    <td class="qty">{{ $item->quantity }}</td>
                    <td class="sku">{{ $item->product?->sku ?? '—' }}</td>
                    <td>{{ $item->product?->name ?? '—' }}</td>
                </tr>
                @endforeach
                @if ($shipment->shipmentItems->count() > 1)
                <tr class="total">
                    <td class="qty">{{ $units }}</td>
                    <td colspan="2">units total</td>
                </tr>
                @endif
            </tbody>
        </table>

        {{-- Row 5: Custom message / return instructions --}}
        @if ($client?->custom_message || $client?->return_instructions)
        <div class="row-footer">
            @if ($client->custom_message)
            <div class="footer-block">{{ $client->custom_message }}</div>
            @endif
            @if ($client->return_instructions)
            <div class="footer-block">
                <span class="footer-label">Returns:</span>
                {{ $client->return_instructions }}
            </div>
            @endif
        </div>
        @endif
    </div>
    @endforeach
</body>
</html>
