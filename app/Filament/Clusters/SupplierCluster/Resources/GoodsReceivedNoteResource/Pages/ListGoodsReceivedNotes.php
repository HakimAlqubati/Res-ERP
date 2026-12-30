<?php

namespace App\Filament\Clusters\SupplierCluster\Resources\GoodsReceivedNoteResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Schemas\Components\Tabs\Tab;
use App\Filament\Clusters\SupplierCluster\Resources\GoodsReceivedNoteResource;
use App\Models\GoodsReceivedNote;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
class ListGoodsReceivedNotes extends ListRecords
{
    protected static string $resource = GoodsReceivedNoteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
            ->visible(fn()=>GoodsReceivedNoteResource::canCreate())
            ,
        ];
    }

    public function getTabs(): array
    {
        return [
            'Active' => Tab::make()
                ->modifyQueryUsing(fn(Builder $query) => $query->active())
                ->icon('heroicon-o-check-circle')
                ->badge(GoodsReceivedNote::query()->active()->count())
                ->badgeColor('success'),
            'Rejected' => Tab::make()
                ->modifyQueryUsing(fn(Builder $query) => $query->rejected())
                ->icon('heroicon-o-exclamation-circle')
                ->badge(GoodsReceivedNote::query()->rejected()->count())
                ->badgeColor('danger'),
            'Cancelled' => Tab::make()
                ->modifyQueryUsing(fn(Builder $query) => $query->cancelled())
                ->icon('heroicon-o-x-circle')
                ->badge(GoodsReceivedNote::query()->cancelled()->count())
                ->badgeColor('danger'),

        ];
    }
}