<x-filament-panels::page>
    <div class="space-y-6">
        {{-- Header Banner --}}
        <div class="rounded-2xl p-6 shadow-lg"
             style="background: linear-gradient(135deg, #0f172a 0%, #1e293b 55%, #312e81 100%); color: #ffffff; border: 1px solid rgba(255,255,255,0.12);">
            <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                <div>
                    <span class="inline-block px-3 py-1 text-xs font-bold uppercase tracking-wider rounded-full mb-2"
                          style="background: rgba(250, 204, 21, 0.2); color: #fde047; border: 1px solid rgba(250, 204, 21, 0.4);">
                        General Messaging Center
                    </span>
                    <h1 class="text-2xl font-extrabold tracking-tight text-white">
                        Send App Notifications to Users &amp; Groups
                    </h1>
                    <p class="text-sm mt-1" style="color: #cbd5e1;">
                        Broadcast announcements, service updates, or operational alerts to all users or specific groups (Riders, Drivers, Chauffeurs, Dispatchers). Messages appear immediately as mobile app notifications.
                    </p>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-5 gap-2 text-center">
                    @foreach(['all' => 'All Users', 'riders' => 'Riders', 'drivers' => 'Drivers', 'chauffeurs' => 'Chauffeurs', 'dispatchers' => 'Dispatchers'] as $key => $label)
                        <div class="rounded-xl px-3 py-2" style="background: rgba(15, 23, 42, 0.65); border: 1px solid rgba(255,255,255,0.12);">
                            <div class="text-lg font-black text-amber-300">{{ $audienceCounts[$key] ?? 0 }}</div>
                            <div class="text-[10px] font-semibold uppercase tracking-wide text-slate-300">{{ $label }}</div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
            {{-- Compose Form --}}
            <div class="lg:col-span-5 bg-white dark:bg-gray-800 rounded-2xl p-6 border border-gray-200 dark:border-gray-700 shadow-sm">
                <h2 class="text-lg font-bold text-gray-900 dark:text-white mb-4">Compose Broadcast Message</h2>

                <form wire:submit.prevent="sendBroadcast" class="space-y-4">
                    <div>
                        <label for="broadcast-target-group" class="block text-xs font-bold uppercase tracking-wider text-gray-600 dark:text-gray-300 mb-1.5">
                            Target Audience
                        </label>
                        <select id="broadcast-target-group" wire:model.live="targetGroup"
                                class="w-full rounded-xl border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-sm text-gray-900 dark:text-white px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-amber-500">
                            @foreach($targetGroups as $value => $label)
                                <option value="{{ $value }}">{{ $label }} ({{ $audienceCounts[$value] ?? 0 }})</option>
                            @endforeach
                        </select>
                        @error('targetGroup')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="broadcast-title" class="block text-xs font-bold uppercase tracking-wider text-gray-600 dark:text-gray-300 mb-1.5">
                            Notification Title
                        </label>
                        <input id="broadcast-title" type="text" wire:model="messageTitle" maxlength="200" required
                               placeholder="e.g., Weekend Promo, Scheduled Maintenance, Safety Update"
                               class="w-full rounded-xl border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-sm text-gray-900 dark:text-white px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-amber-500" />
                        @error('messageTitle')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="broadcast-body" class="block text-xs font-bold uppercase tracking-wider text-gray-600 dark:text-gray-300 mb-1.5">
                            Message Body
                        </label>
                        <textarea id="broadcast-body" wire:model="messageBody" rows="5" maxlength="2000" required
                                  placeholder="Write the message you want delivered to the selected users' mobile apps..."
                                  class="w-full rounded-xl border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-sm text-gray-900 dark:text-white px-3.5 py-2.5 focus:outline-none focus:ring-2 focus:ring-amber-500"></textarea>
                        @error('messageBody')
                            <p class="mt-1 text-xs text-rose-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="pt-2">
                        <button type="submit" wire:loading.attr="disabled"
                                class="w-full py-3 px-5 rounded-xl font-extrabold text-sm text-slate-950 bg-amber-400 hover:bg-amber-500 transition shadow-md cursor-pointer disabled:opacity-60">
                            <span wire:loading.remove wire:target="sendBroadcast">
                                Send Notification to {{ $audienceCounts[$targetGroup] ?? 0 }} Recipient(s)
                            </span>
                            <span wire:loading wire:target="sendBroadcast">
                                Sending Broadcast...
                            </span>
                        </button>
                    </div>
                </form>
            </div>

            {{-- Sent Broadcast History --}}
            <div class="lg:col-span-7 bg-white dark:bg-gray-800 rounded-2xl p-6 border border-gray-200 dark:border-gray-700 shadow-sm">
                <div class="flex items-center justify-between mb-4">
                    <div>
                        <h2 class="text-lg font-bold text-gray-900 dark:text-white">Broadcast History</h2>
                        <p class="text-xs text-gray-500 dark:text-gray-400">All timestamps shown in Ghana local time (GMT).</p>
                    </div>
                    <span class="px-2.5 py-1 rounded-full text-xs font-bold bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200">
                        {{ count($broadcastHistory) }} Sent
                    </span>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-gray-50 dark:bg-gray-900/50 text-gray-500 dark:text-gray-400 uppercase">
                            <tr>
                                <th class="py-2.5 px-3">Date (GMT)</th>
                                <th class="py-2.5 px-3">Target Group</th>
                                <th class="py-2.5 px-3">Title &amp; Message</th>
                                <th class="py-2.5 px-3 text-right">Recipients</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-700/60">
                            @forelse($broadcastHistory as $item)
                                <tr class="hover:bg-gray-50/50 dark:hover:bg-gray-700/30">
                                    <td class="py-3 px-3 whitespace-nowrap text-gray-500 dark:text-gray-400">
                                        <div>{{ $item['sent_at'] }}</div>
                                        <div class="text-[10px] text-gray-400">by {{ $item['sent_by'] }}</div>
                                    </td>
                                    <td class="py-3 px-3">
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-200">
                                            {{ $item['target_group'] }}
                                        </span>
                                    </td>
                                    <td class="py-3 px-3 max-w-md">
                                        <div class="font-bold text-gray-900 dark:text-white">{{ $item['title'] }}</div>
                                        <div class="text-gray-600 dark:text-gray-300 mt-0.5 line-clamp-2">{{ $item['message'] }}</div>
                                    </td>
                                    <td class="py-3 px-3 text-right whitespace-nowrap">
                                        <div class="font-bold text-emerald-600 dark:text-emerald-400">{{ $item['recipients_count'] }} users</div>
                                        <div class="text-[10px] text-gray-400">{{ $item['push_sent_count'] }} push tokens</div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="py-8 text-center text-gray-400">
                                        No broadcast messages sent yet. Use the form on the left to notify users.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
