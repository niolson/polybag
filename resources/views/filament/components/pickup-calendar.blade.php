{{-- The coming twelve months of days without pickup at a Location: PickupClosureForm::calendar(). `$days` is null with no Location. --}}
<div class="space-y-3 text-sm text-gray-700 dark:text-gray-300">
    @if ($days === null)
        <p>Save the warehouse to see its days without pickup.</p>
    @else
        <p class="text-gray-500 dark:text-gray-400">
            @if ($usHolidays)
                Built-in holidays follow each carrier's published schedule; a carrier PolyBag has no schedule for skips all eleven federal holidays. Delivery commitments skip every federal holiday, whichever carrier works it. Saved closures appear here after the form is saved.
            @else
                Locations outside the US have no built-in holidays: only the closures saved here. Saved closures appear here after the form is saved.
            @endif
        </p>

        @if (empty($days))
            <p>No days without pickup in the next twelve months.</p>
        @else
            <table class="w-full text-left">
                <thead class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="py-2 pe-4">Date</th>
                        <th class="py-2 pe-4">Day</th>
                        <th class="py-2">No pickup</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($days as $day)
                        <tr>
                            <td class="py-2 pe-4 whitespace-nowrap">{{ $day['date']->format('D, M j, Y') }}</td>
                            <td class="py-2 pe-4">
                                {{ $day['name'] }}
                                @if ($day['closure'])
                                    <span class="text-gray-500 dark:text-gray-400">(closure)</span>
                                @endif
                            </td>
                            <td class="py-2">
                                @if ($day['carriers'] === null)
                                    Every carrier
                                @elseif ($day['carriers'] === [])
                                    <span class="text-gray-500 dark:text-gray-400">Every active carrier picks up</span>
                                @else
                                    {{ implode(', ', $day['carriers']) }}
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @endif
</div>
