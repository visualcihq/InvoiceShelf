<?php

use App\Domains\Accounts\Models\User;
use App\Domains\Contacts\Models\Customer;
use App\Domains\Money\Models\Currency;
use App\Domains\Receivables\Models\Payment;
use App\Domains\Receivables\Models\PaymentAllocation;
use App\Domains\Sales\Models\Estimate;
use App\Domains\Sales\Models\EstimateItem;
use App\Domains\Sales\Models\Invoice;
use App\Domains\Sales\Models\InvoiceItem;
use Carbon\Carbon;
use Faker\Generator;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\get;

/**
 * Renders every stock PDF template from the same data on every run and saves
 * the PDFs for VisualCI, which shows the ones a pull request changes side by
 * side for review.
 *
 * Runs only when VISUALCI_OUT names a folder. The clock and Faker are fixed,
 * and every date the factories would draw relative to today is set here, so
 * two runs of the same commit produce the same pages.
 */
beforeEach(function () {
    if (! getenv('VISUALCI_OUT')) {
        $this->markTestSkipped('Set VISUALCI_OUT to save the PDFs for VisualCI.');
    }

    Carbon::setTestNow('2026-11-16 09:00:00');
    app(Generator::class)->seed(20261116);
    mt_srand(20261116);

    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    Artisan::call('db:seed', ['--class' => 'DemoSeeder', '--force' => true]);

    $user = User::find(1);
    $this->company = $user->companies()->first();
    Sanctum::actingAs($user, ['*']);

    $this->currencyId = Currency::where('code', 'USD')->value('id');
    $this->customer = Customer::factory()->create([
        'company_id' => $this->company->id,
        'currency_id' => $this->currencyId,
        'name' => 'Brandt & Söhne KG',
        'contact_name' => 'Jonas Brandt',
        'email' => 'rechnung@brandt.example',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Three lines of work with totals that add up, the same on every document (amounts in cents). */
function galleryLines(): array
{
    return [
        ['name' => 'Design workshop', 'description' => 'Half-day workshop with the brand team', 'quantity' => 1, 'price' => 120000],
        ['name' => 'Frontend development', 'description' => 'Checkout and account pages', 'quantity' => 24, 'price' => 9500],
        ['name' => 'Hosting', 'description' => 'Managed hosting, November 2026', 'quantity' => 1, 'price' => 2500],
    ];
}

function galleryDocumentFields($test): array
{
    $subTotal = collect(galleryLines())->sum(fn ($line) => $line['quantity'] * $line['price']);

    return [
        'company_id' => $test->company->id,
        'customer_id' => $test->customer->id,
        'currency_id' => $test->currencyId,
        'exchange_rate' => 1,
        'notes' => 'Thank you for your business.',
        'discount_type' => 'fixed',
        'discount_val' => 0,
        'discount' => 0,
        'tax' => 0,
        'sub_total' => $subTotal,
        'total' => $subTotal,
        'base_sub_total' => $subTotal,
        'base_total' => $subTotal,
        'base_discount_val' => 0,
        'base_tax' => 0,
    ];
}

function galleryItems(string $factory, string $foreignKey, int $documentId, int $companyId): void
{
    foreach (galleryLines() as $line) {
        $total = $line['quantity'] * $line['price'];
        $factory::factory()->create($line + [
            $foreignKey => $documentId,
            'company_id' => $companyId,
            'total' => $total,
            'discount_type' => 'fixed',
            'discount_val' => 0,
            'discount' => 0,
            'tax' => 0,
            'exchange_rate' => 1,
            'base_price' => $line['price'],
            'base_total' => $total,
            'base_discount_val' => 0,
            'base_tax' => 0,
        ]);
    }
}

function saveGalleryPdf(string $name, string $url): void
{
    $response = get($url);
    $response->assertOk();

    $folder = getenv('VISUALCI_OUT');
    is_dir($folder) || mkdir($folder, 0777, true);
    file_put_contents("{$folder}/{$name}.pdf", $response->getContent());
}

test('invoice templates', function (string $template) {
    $invoice = Invoice::factory()->create(galleryDocumentFields($this) + [
        'template_name' => $template,
        'due_amount' => galleryDocumentFields($this)['total'],
        'base_due_amount' => galleryDocumentFields($this)['total'],
        'invoice_number' => 'INV-000042',
        'invoice_date' => '2026-11-02',
        'due_date' => '2026-12-02',
    ]);
    galleryItems(InvoiceItem::class, 'invoice_id', $invoice->id, $this->company->id);

    saveGalleryPdf($template, "/invoices/pdf/{$invoice->unique_hash}");
})->with(['invoice1', 'invoice2', 'invoice3']);

test('estimate templates', function (string $template) {
    $estimate = Estimate::factory()->create(galleryDocumentFields($this) + [
        'template_name' => $template,
        'estimate_number' => 'EST-000042',
        'estimate_date' => '2026-11-02',
        'expiry_date' => '2026-12-02',
    ]);
    galleryItems(EstimateItem::class, 'estimate_id', $estimate->id, $this->company->id);

    saveGalleryPdf($template, "/estimates/pdf/{$estimate->unique_hash}");
})->with(['estimate1', 'estimate2', 'estimate3']);

test('payment receipt with allocated invoices and remaining credit', function () {
    $invoices = collect(['INV-000040', 'INV-000041'])->map(fn ($number) => Invoice::factory()->create([
        'company_id' => $this->company->id,
        'customer_id' => $this->customer->id,
        'invoice_number' => $number,
        'currency_id' => $this->currencyId,
        'invoice_date' => '2026-10-01',
        'due_date' => '2026-10-31',
    ]));
    $payment = Payment::factory()->create([
        'company_id' => $this->company->id,
        'customer_id' => $this->customer->id,
        'payment_number' => 'PAY-000042',
        'currency_id' => $this->currencyId,
        'notes' => 'Paid by bank transfer.',
        'payment_date' => '2026-11-10',
        'amount' => 100000,
        'base_amount' => 100000,
    ]);
    foreach ([[$invoices[0], 30000], [$invoices[1], 40000]] as [$invoice, $amount]) {
        PaymentAllocation::factory()->create([
            'payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'base_amount' => $amount,
        ]);
    }

    saveGalleryPdf('payment', "/payments/pdf/{$payment->unique_hash}");
});
