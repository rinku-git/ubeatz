@php
    $active = $this->activeRun();
    $runs = $this->runs();
    $libraryAvailable = $this->libraryAvailable();
    $libraryPath = $this->libraryPath();
@endphp

<x-filament-panels::page>
    @unless ($libraryAvailable)
        <div class="mb-6 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300">
            <p class="font-semibold">La biblioteca local no está disponible en este servidor.</p>
            <p class="mt-1">
                La ruta configurada (<code class="font-mono">{{ $libraryPath ?: '(sin configurar)' }}</code>) no existe aquí.
                En producción importa desde tu PC con
                <code class="font-mono">php artisan catalog:import --env=production --sync</code>.
                El progreso y el resultado se verán en esta misma página.
            </p>
        </div>
    @endunless

    <div @if ($active) wire:poll.3s @endif>
        @if ($active)
            <div class="mb-6 rounded-xl border border-gray-200 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-gray-900">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 class="text-base font-semibold text-gray-900 dark:text-white">Importación en curso</h2>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            Iniciada {{ $active->started_at?->diffForHumans() }} — {{ $active->root }}
                        </p>
                    </div>
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-blue-100 px-3 py-1 text-xs font-semibold text-blue-700 dark:bg-blue-500/20 dark:text-blue-300">
                        <span class="relative flex h-2 w-2">
                            <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-blue-400 opacity-75"></span>
                            <span class="relative inline-flex h-2 w-2 rounded-full bg-blue-500"></span>
                        </span>
                        {{ $active->status->label() }}
                    </span>
                </div>

                @php($percent = $active->progressPercent())
                <div class="mt-5">
                    <div class="flex items-center justify-between text-sm">
                        <span class="text-gray-600 dark:text-gray-300">{{ $active->processed_songs + $active->failed_songs }} / {{ $active->total_songs }} canciones</span>
                        <span class="font-semibold text-gray-900 dark:text-white">{{ $percent }}%</span>
                    </div>
                    <div class="mt-2 h-3 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                        <div class="h-full rounded-full bg-blue-600 transition-all duration-300" style="width: {{ $percent }}%"></div>
                    </div>
                    <div class="mt-3 grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
                        <div class="text-gray-600 dark:text-gray-300">Pendientes <span class="font-semibold text-gray-900 dark:text-white">{{ $active->pendingCount() }}</span></div>
                        <div class="text-gray-600 dark:text-gray-300">Procesadas <span class="font-semibold text-gray-900 dark:text-white">{{ $active->processed_songs }}</span></div>
                        <div class="text-gray-600 dark:text-gray-300">Fallidas <span class="font-semibold text-red-600 dark:text-red-400">{{ $active->failed_songs }}</span></div>
                        <div class="text-gray-600 dark:text-gray-300">Con letra <span class="font-semibold text-gray-900 dark:text-white">{{ $active->lyrics_songs }}</span></div>
                    </div>
                </div>
            </div>
        @endif
    </div>

    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900">
        <div class="border-b border-gray-200 px-6 py-4 dark:border-white/10">
            <h2 class="text-base font-semibold text-gray-900 dark:text-white">Últimas importaciones</h2>
        </div>

        @if ($runs->isEmpty())
            <p class="px-6 py-8 text-center text-sm text-gray-500 dark:text-gray-400">Aún no hay importaciones registradas.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-gray-50 text-xs uppercase tracking-wide text-gray-500 dark:bg-gray-800/60 dark:text-gray-400">
                        <tr>
                            <th class="px-6 py-3">Inicio</th>
                            <th class="px-6 py-3">Estado</th>
                            <th class="px-6 py-3">Canciones</th>
                            <th class="px-6 py-3">Con letra</th>
                            <th class="px-6 py-3">Fallidas</th>
                            <th class="px-6 py-3">Origen</th>
                            <th class="px-6 py-3">Duración</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($runs as $run)
                            <tr class="hover:bg-gray-50 dark:hover:bg-white/5">
                                <td class="px-6 py-3 text-gray-700 dark:text-gray-200">
                                    {{ $run->started_at?->format('d/m/Y H:i') }}
                                    @if ($run->error)
                                        <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $run->error }}</p>
                                    @endif
                                </td>
                                <td class="px-6 py-3">
                                    @php($classes = [
                                        'Queued' => 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200',
                                        'Running' => 'bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300',
                                        'Completed' => 'bg-green-100 text-green-700 dark:bg-green-500/20 dark:text-green-300',
                                        'Failed' => 'bg-red-100 text-red-700 dark:bg-red-500/20 dark:text-red-300',
                                        'Cancelled' => 'bg-amber-100 text-amber-700 dark:bg-amber-500/20 dark:text-amber-300',
                                    ][$run->status->name] ?? 'bg-gray-100 text-gray-700')
                                    <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $classes }}">
                                        {{ $run->status->label() }}
                                    </span>
                                </td>
                                <td class="px-6 py-3 text-gray-700 dark:text-gray-200">{{ $run->processed_songs }} / {{ $run->total_songs }}</td>
                                <td class="px-6 py-3 text-gray-700 dark:text-gray-200">{{ $run->lyrics_songs }}</td>
                                <td class="px-6 py-3">
                                    @if ($run->failed_songs > 0)
                                        <span class="font-semibold text-red-600 dark:text-red-400">{{ $run->failed_songs }}</span>
                                    @else
                                        <span class="text-gray-400">—</span>
                                    @endif
                                </td>
                                <td class="px-6 py-3 text-gray-700 dark:text-gray-200">{{ $run->user?->name ?? 'CLI' }}</td>
                                <td class="px-6 py-3 text-gray-500 dark:text-gray-400">{{ $run->duration() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</x-filament-panels::page>
