import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/layouts/app-layout';

interface PriceRow {
    currency: string;
    monthly: number;
    yearly: number;
    vip_monthly: number;
    vip_yearly: number;
}

interface Props {
    profile: {
        ref_code: string;
        creator_type: string;
        is_vip: boolean;
        subscriptions_enabled: boolean;
        in_platform_pass: boolean;
    };
    prices: Record<string, Partial<PriceRow>>;
    defaults: Record<string, PriceRow>;
}

const REGIONS = [
    { id: 'nigeria', label: 'Nigeria' },
    { id: 'rest_of_africa', label: 'Rest of Africa' },
    { id: 'uk', label: 'United Kingdom' },
    { id: 'us_rest_of_world', label: 'US & Rest of World' },
    { id: 'europe', label: 'Europe' },
];

const TIERS = [
    { key: 'monthly' as const, label: 'Monthly' },
    { key: 'yearly' as const, label: 'Yearly' },
    { key: 'vip_monthly' as const, label: 'VIP Monthly' },
    { key: 'vip_yearly' as const, label: 'VIP Yearly' },
];

type PriceEntry = { monthly: number | string; yearly: number | string; vip_monthly: number | string; vip_yearly: number | string };

export default function CreatorSettings({ profile, prices, defaults }: Props) {
    const [region, setRegion] = useState('nigeria');

    const emptyPrices = Object.fromEntries(
        REGIONS.map((r) => [
            r.id,
            {
                monthly: prices[r.id]?.monthly ?? '',
                yearly: prices[r.id]?.yearly ?? '',
                vip_monthly: prices[r.id]?.vip_monthly ?? '',
                vip_yearly: prices[r.id]?.vip_yearly ?? '',
            },
        ])
    ) as Record<string, PriceEntry>;

    const form = useForm({
        subscriptions_enabled: profile.subscriptions_enabled,
        prices: emptyPrices,
    });

    const setPrice = (tier: keyof PriceEntry, value: string) => {
        form.setData('prices', {
            ...form.data.prices,
            [region]: {
                ...form.data.prices[region],
                [tier]: value === '' ? '' : Number(value),
            },
        });
    };

    const currency = defaults[region]?.currency ?? 'NGN';

    return (
        <AppLayout>
            <Head title="Creator settings" />
            <div className="mx-auto max-w-3xl space-y-8 p-6 md:p-10">
                <div>
                    <p className="text-xs font-bold tracking-widest uppercase opacity-60">Creator</p>
                    <h1 className="mt-1 text-3xl font-bold">Subscription settings</h1>
                    <p className="mt-2 text-sm opacity-70">
                        Set what viewers pay to subscribe to you. Leave a field empty to use Ulo's default price.
                        Your share is 70% (80% for VIP creators); Ulo keeps the rest.
                    </p>
                </div>

                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/creator/settings', { preserveScroll: true });
                    }}
                    className="space-y-6"
                >
                    <label className="flex items-center gap-3 rounded-xl border p-4">
                        <input
                            type="checkbox"
                            checked={form.data.subscriptions_enabled}
                            onChange={(e) => form.setData('subscriptions_enabled', e.target.checked)}
                        />
                        <span className="text-sm font-semibold">Accept subscriptions</span>
                    </label>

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

                    <p className="text-xs opacity-60">
                        Prices in {currency} minor units (kobo/cents/pence) for {REGIONS.find((r) => r.id === region)?.label}.
                    </p>

                    <div className="grid gap-4 sm:grid-cols-2">
                        {TIERS.map((tier) => (
                            <label key={tier.key} className="space-y-1 text-sm">
                                <span className="font-semibold">{tier.label}</span>
                                <input
                                    type="number"
                                    min={100}
                                    value={form.data.prices[region][tier.key]}
                                    onChange={(e) => setPrice(tier.key, e.target.value)}
                                    placeholder={String(defaults[region]?.[tier.key] ?? '')}
                                    className="w-full rounded-xl border px-4 py-3"
                                />
                            </label>
                        ))}
                    </div>

                    {Object.keys(form.errors).length > 0 && (
                        <p className="text-xs text-red-500">
                            {Object.values(form.errors).join(' ')}
                        </p>
                    )}

                    <button
                        type="submit"
                        disabled={form.processing}
                        className="rounded-xl bg-black px-6 py-3 text-sm font-semibold text-white disabled:opacity-50"
                    >
                        Save settings
                    </button>
                </form>

                <p className="text-xs opacity-60">
                    Ulo Pass participation is managed by Ulo: {profile.in_platform_pass ? 'you are included.' : 'you are not included yet.'}
                </p>
            </div>
        </AppLayout>
    );
}
