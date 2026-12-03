<?php

namespace App\Services\ShippingRules\Conditions;

use App\Contracts\ShippingRuleCondition;
use App\DataTransferObjects\Shipping\RuleContext;
use App\Enums\RuleConditionOutcome;
use App\Models\Channel;
use Filament\Forms\Components\Select;

class ChannelCondition implements ShippingRuleCondition
{
    public function key(): string
    {
        return 'channel';
    }

    public function label(): string
    {
        return 'Sales Channel';
    }

    public function icon(): string
    {
        return 'heroicon-o-shopping-bag';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function formSchema(): array
    {
        return [
            Select::make('operator')
                ->options([
                    'is' => 'Is',
                    'is_not' => 'Is not',
                ])
                ->default('is')
                ->required(),
            Select::make('channel_id')
                ->label('Channel')
                ->options(fn () => Channel::pluck('name', 'id'))
                ->searchable()
                ->required(),
        ];
    }

    public function summarize(array $data): string
    {
        $channelId = $data['channel_id'] ?? null;
        $channel = $channelId ? Channel::find($channelId)?->name : '?';
        $prefix = ($data['operator'] ?? 'is') === 'is_not' ? 'Not ' : '';

        return "{$prefix}Channel: {$channel}";
    }

    /**
     * A channel deleted since the rule was written is unreadable: "is" would
     * never match again, and "is not" would match everything.
     */
    public function clause(array $data): ?string
    {
        $channelId = $data['channel_id'] ?? null;
        $operator = $data['operator'] ?? 'is';
        $channel = is_numeric($channelId) ? Channel::find((int) $channelId)?->name : null;

        if ($channel === null || ! in_array($operator, ['is', 'is_not'], true)) {
            return null;
        }

        return $operator === 'is_not' ? "the channel is not {$channel}" : "the channel is {$channel}";
    }

    public function evaluate(RuleContext $context, array $data): RuleConditionOutcome
    {
        $operator = $data['operator'] ?? 'is';
        $channelId = $data['channel_id'] ?? null;

        if (! in_array($operator, ['is', 'is_not'], true)
            || ! is_numeric($channelId)
            || ! Channel::whereKey((int) $channelId)->exists()) {
            return RuleConditionOutcome::Unreadable;
        }

        return RuleConditionOutcome::fromMatch((int) $context->shipment->channel_id === (int) $channelId)
            ->negatedWhen($operator === 'is_not');
    }
}
