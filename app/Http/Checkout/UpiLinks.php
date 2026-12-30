<?php

namespace App\Http\Checkout;

use App\Domain\PaymentAccount\Models\PaymentAccount;
use App\Domain\Transaction\Models\Transaction;
use BaconQrCode\Renderer\Color\Rgb;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\Fill;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * UPI payment links (NPCI "upi://pay") for the checkout QR and app icons. The amount and
 * our reference are written into the code when the customer reaches checkout,
 * so a scan opens that exact price.
 */
final class UpiLinks
{
    /**
     * Popular apps the customer can open from the payment page (UX-89):
     * name, Android package, iPhone link, App Store id. Logos are in
     * public/images/checkout/apps/{key}.png.
     */
    private const array APPS = [
        'gpay' => ['Google Pay', 'com.google.android.apps.nbu.paisa.user', 'tez://upi/pay', '1193357041'],
        'phonepe' => ['PhonePe', 'com.phonepe.app', 'phonepe://pay', '1170055821'],
        'paytm' => ['Paytm', 'net.one97.paytm', 'paytmmp://pay', '473941634'],
        'bhim' => ['BHIM', 'in.org.npci.upiapp', 'bhim://upi/pay', '1200315258'],
        'cred' => ['CRED', 'com.dreamplug.androidapp', 'credpay://upi/pay', '1428580080'],
        'amazonpay' => ['Amazon Pay', 'in.amazon.mShop.android.shopping', 'amazonpay://upi/pay', '1478350915'],
        'mobikwik' => ['MobiKwik', 'com.mobikwik_new', 'mobikwik://upi/pay', '600002523'],
    ];

    /**
     * @return array<string, string>
     */
    private static function params(PaymentAccount $account, Transaction $payin): array
    {
        return array_filter([
            'pa' => (string) $account->upi_id_encrypted,
            'pn' => (string) ($account->upi_display_name ?? $account->account_holder_name),
            'am' => number_format($payin->amount / 100, 2, '.', ''),
            'cu' => 'INR',
            'tn' => $payin->reference,
            'tr' => $payin->reference,
        ], fn ($value) => $value !== '');
    }

    public static function link(PaymentAccount $account, Transaction $payin): string
    {
        return 'upi://pay?'.http_build_query(self::params($account, $payin), '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Links that open one app with the payment filled in. On Android the
     * browser opens Google Play by itself when the app is not installed (so no
     * fallback URL is set); an iPhone can't, so the page offers `app_store`.
     *
     * No `tr` here: it marks a merchant payment, and our UPI IDs are personal,
     * so some apps refuse a tapped link that carries it. The QR keeps it.
     *
     * @return list<array{app: string, name: string, android: string, ios: string, app_store: string}>
     */
    public static function apps(PaymentAccount $account, Transaction $payin): array
    {
        $params = self::params($account, $payin);
        unset($params['tr']);
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return array_map(fn (string $key, array $app) => [
            'app' => $key,
            'name' => $app[0],
            'android' => "intent://pay?{$query}#Intent;scheme=upi;package={$app[1]};end",
            'ios' => "{$app[2]}?{$query}",
            'app_store' => "https://apps.apple.com/in/app/id{$app[3]}",
        ], array_keys(self::APPS), self::APPS);
    }

    public static function qrSvg(PaymentAccount $account, Transaction $payin): string
    {
        $svg = (new Writer(new ImageRenderer(
            new RendererStyle(220, 1, null, null, Fill::uniformColor(new Rgb(255, 255, 255), new Rgb(15, 23, 42))),
            new SvgImageBackEnd,
        )))->writeString(self::link($account, $payin));

        return trim(substr($svg, (int) strpos($svg, "\n") + 1));
    }
}
