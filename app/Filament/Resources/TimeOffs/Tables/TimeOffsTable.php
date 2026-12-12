<?php

namespace App\Filament\Resources\TimeOffs\Tables;

use App\Booking\TimeOffs;
use App\Filament\CurrentAdmin;
use App\Filament\StudioTime;
use App\Models\TimeOff;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TimeOffsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('specialist'))
            ->defaultSort('starts_at')
            ->emptyStateHeading('No time off')
            ->columns([
                TextColumn::make('specialist.name')
                    ->label('Who is off')
                    ->placeholder('Whole studio'),
                TextColumn::make('starts_at')
                    ->label(fn () => 'When ('.StudioTime::label().')')
                    ->formatStateUsing(fn (TimeOff $record) => self::period($record))
                    ->sortable(),
                TextColumn::make('reason')
                    ->placeholder('—')
                    ->wrap(),
            ])
            ->filters([
                TernaryFilter::make('current')
                    ->label('Period')
                    ->placeholder('All')
                    ->trueLabel('Now and coming')
                    ->falseLabel('Past')
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query) => $query->where('ends_at', '>', CarbonImmutable::now()),
                        false: fn (Builder $query) => $query->where('ends_at', '<=', CarbonImmutable::now()),
                    ),
            ])
            ->recordActions([
                Action::make('remove')
                    ->label('Remove')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Remove this time off?')
                    ->modalDescription('The time becomes free for bookings again. Cancelled bookings stay cancelled; bookings you kept are no longer marked as on a closed day.')
                    ->modalSubmitActionLabel('Remove')
                    ->action(function (TimeOff $record): void {
                        app(TimeOffs::class)->remove($record, CurrentAdmin::get());
                        Notification::make()->success()->title('Time off removed')->send();
                    }),
            ]);
    }

    /**
     * "Mon, Jan 11 – Wed, Jan 13, 2027 (whole days)" or "Mon, Jan 11, 14:00–16:00".
     */
    public static function period(TimeOff $timeOff): string
    {
        $from = StudioTime::local($timeOff->starts_at);
        $until = StudioTime::local($timeOff->ends_at);

        if ($from->format('H:i') === '00:00' && $until->format('H:i') === '00:00') {
            $last = $until->subDay();

            return $from->isSameDay($last)
                ? $from->format('D, M j, Y').' (whole day)'
                : $from->format('D, M j').' – '.$last->format('D, M j, Y').' (whole days)';
        }

        return $from->isSameDay($until)
            ? $from->format('D, M j, Y, H:i').'–'.$until->format('H:i')
            : $from->format('D, M j, H:i').' – '.$until->format('D, M j, Y, H:i');
    }
}
