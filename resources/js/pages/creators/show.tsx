import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import GuestLayout from '@/layouts/guest-layout';

interface CreatorStory {
    id: number;
    uuid: string;
    title: string;
}

interface PriceRow {
    currency: string;
    monthly: number;
    yearly: number;
    vip_monthly: number;
    vip_yearly: number;
}

interface Props {
    title: string;
    creator: {
        name: string | null;
        ref_code: string;
        creator_type: string;
        is_vip: boolean;
    };
    stories: CreatorStory[];
    isGuest: boolean;
    isOwner: boolean;
    isFollowing: boolean;
    isSubscribed: boolean;
    followersCount: number;
    subscriptionsEnabled: boolean;
    prices: Record<string, PriceRow>;
}

const REGIONS = [
    { id: 'nigeria', label: 'Nigeria' },
    { id: 'rest_of_africa', label: 'Rest of Africa' },
    { id: 'uk', label: 'United Kingdom' },
    { id: 'us_rest_of_world', label: 'US & Rest of World' },
    { id: 'europe', label: 'Europe' },
];

function money(minor: number, currency: string): string {
    const amount = minor / 100;
    const symbol = currency === 'NGN' ? '₦' : currency === 'GBP' ? '£' : currency === 'EUR' ? '€' : '$';
    return `${symbol}${amount.toLocaleString(undefined, { minimumFractionDigits: amount % 1 === 0 ? 0 : 2 })}`;
}

export default function CreatorShow({
    title,
    creator,
    stories,
    isGuest,
    isOwner,
    isFollowing,
    isSubscribed,
    followersCount,
    subscriptionsEnabled,
    prices,
}: Props) {
    const [region, setRegion] = useState('nigeria');
    const priceRow = prices[region];

    const tiers = [
        { id: 'viewer_monthly', label: 'Monthly', amount: priceRow?.monthly, hint: 'Standard' },
        { id: 'viewer_yearly', label: 'Yearly', amount: priceRow?.yearly, hint: 'Standard · best value' },
        { id: 'viewer_vip_monthly', label: 'VIP Monthly', amount: priceRow?.vip_monthly, hint: 'VIP content' },
        { id: 'viewer_vip_yearly', label: 'VIP Yearly', amount: priceRow?.vip_yearly, hint: 'VIP · best value' },
    ];

    return (
        <GuestLayout>
            <Head title={title} />
            <div className="mx-auto max-w-3xl space-y-8 px-6 py-24">
                <div>
                    <p className="text-xs font-bold uppercase opacity-60">
                        {creator.is_vip ? 'VIP Creator' : 'Creator'}
                    </p>
                    <h1 className="mt-1 text-3xl font-bold">{creator.name ?? 'Creator'}</h1>
                    <p className="mt-1 text-sm opacity-60">
                        {followersCount} follower{followersCount === 1 ? '' : 's'}
                    </p>

                    {isOwner && (
                        <a href="/creator/settings" className="mt-4 inline-block text-sm underline">
                            Subscription settings
                        </a>
                    )}

                    {!isGuest && !isOwner && (
                        <button
                            type="button"
                            onClick={() =>
                                isFollowing
                                    ? router.delete(`/creators/${creator.ref_code}/follow`)
                                    : router.post(`/creators/${creator.ref_code}/follow`)
                            }
                            className="mt-4 rounded-lg border px-5 py-2.5 text-sm font-semibold"
                        >
                            {isFollowing ? 'Following' : 'Follow'}
                        </button>
                    )}
                </div>

                {subscriptionsEnabled && (
                    <section className="space-y-3">
                        <h2 className="text-xl font-semibold">Subscribe</h2>

                        <div className="flex flex-wrap gap-2">
                            {REGIONS.map((r) => (
                                <button
                                    key={r.id}
                                    type="button"
                                    onClick={() => setRegion(r.id)}
                                    className={`rounded-full border px-3 py-1.5 text-xs font-semibold ${
                                        region === r.id ? 'border-black bg-black text-white' : 'opacity-70'
                                    }`}
                                >
                                    {r.label}
                                </button>
                            ))}
                        </div>

                        {isSubscribed ? (
                            <p className="rounded-xl border border-green-500/30 bg-green-500/5 p-4 text-sm">
                                You are subscribed to this creator.
                            </p>
                        ) : isGuest ? (
                            <p className="text-sm opacity-70">Sign in to subscribe.</p>
                        ) : (
                            <div className="space-y-2">
                                {tiers.map((tier) => (
                                    <button
                                        key={tier.id}
                                        type="button"
                                        onClick={() =>
                                            router.post(`/creators/${creator.ref_code}/subscribe`, {
                                                region,
                                                tier: tier.id,
                                                provider: region === 'nigeria' ? 'paystack' : 'stripe',
                                            })
                                        }
                                        className="flex w-full items-center justify-between rounded-xl border p-4 text-left"
                                    >
                                        <span>
                                            <span className="block text-sm font-semibold">{tier.label}</span>
                                            <span className="block text-xs opacity-60">{tier.hint}</span>
                                        </span>
                                        <span className="text-sm font-semibold">
                                            {tier.amount != null && priceRow ? money(tier.amount, priceRow.currency) : '—'}
                                        </span>
                                    </button>
                                ))}
                            </div>
                        )}
                    </section>
                )}

                <section>
                    <h2 className="mb-3 text-xl font-semibold">Free stories</h2>
                    {stories.length === 0 ? (
                        <p className="text-sm opacity-60">No public stories yet.</p>
                    ) : (
                        <ul className="space-y-3">
                            {stories.map((s) => (
                                <li key={s.id} className="rounded-xl border p-4">
                                    {s.title}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </GuestLayout>
    );
}
