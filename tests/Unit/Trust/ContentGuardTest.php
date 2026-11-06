<?php

namespace Tests\Unit\Trust;

use App\Modules\Trust\Enums\ScanVerdict;
use App\Modules\Trust\Services\ContentGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SAF02 evasion variants (AT16, AT70) and SAF05 benign text (AT17).
 */
class ContentGuardTest extends TestCase
{
    private ContentGuard $guard;

    protected function setUp(): void
    {
        $this->guard = new ContentGuard;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function blocked(): array
    {
        return [
            'plain phone' => ['Call 08031234567', 'phone_number'],
            'spaced phone' => ['0803 123 4567', 'phone_number'],
            'dashed phone' => ['080-3123-4567', 'phone_number'],
            'dotted phone' => ['0803.123.4567', 'phone_number'],
            'international' => ['+234 803 123 4567', 'phone_number'],
            'without leading zero' => ['reach 8031234567', 'phone_number'],
            'English words' => ['zero eight zero three one two three four five six seven', 'phone_number'],
            'double and triple' => ['zero eight zero three one two three four double five six', 'phone_number'],
            'Igbo words' => ['efu asato efu ato otu abuo ato ano ise isii asaa', 'phone_number'],
            'Igbo words with diacritics' => ['efu asatọ efu atọ otu abụọ atọ anọ ise isii asaa', 'phone_number'],
            'full-width digits' => ['０８０３１２３４５６７', 'phone_number'],
            'zero-width spaces' => ["0803\u{200B}123\u{200B}4567", 'phone_number'],
            'look-alike letters' => ['O8O3 l23 4567', 'phone_number'],
            'Pidgin phrasing' => ['my line na 0803 123 4567', 'phone_number'],
            'email' => ['write ada.obi@gmail.com', 'email'],
            'disguised email' => ['ada obi (at) gmail (dot) com', 'email'],
            'WhatsApp link' => ['chat wa.me/2348031234567', 'link'],
            'web link' => ['see https://example.com/shop', 'link'],
            'bank account' => ['Pay into my account 0123456789 GTB', 'bank_account'],
        ];
    }

    #[DataProvider('blocked')]
    public function test_contact_and_payment_details_are_blocked(string $text, string $reason): void
    {
        $result = $this->guard->scan($text);

        $this->assertSame(ScanVerdict::Block, $result->verdict, "Expected block for: {$text}");
        $this->assertContains($reason, $result->reasons);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function held(): array
    {
        return [
            'social app' => ['Chat me on WhatsApp', 'social_app'],
            'handle' => ['Follow @adashop for more', 'handle'],
            'payment phrase' => ['Pay me outside the app, it is cheaper', 'payment_phrase'],
            'unexplained long number' => ['Serial 1234567890', 'long_number'],
            'missing space looks like a domain' => ['Delivery available.Shop open daily', 'domain'],
            'partial number with a phrase' => ['call me on 0803123', 'partial_number'],
        ];
    }

    #[DataProvider('held')]
    public function test_uncertain_cases_go_to_review_not_punishment(string $text, string $reason): void
    {
        $result = $this->guard->scan($text);

        $this->assertSame(ScanVerdict::Hold, $result->verdict, "Expected hold for: {$text}");
        $this->assertContains($reason, $result->reasons);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function benign(): array
    {
        return [
            'price and delivery' => ['Price ₦25,000. Delivery within Warri in 2 days.'],
            'price range' => ['Price range 25,000 - 30,000 depending on size'],
            'large price' => ['Toyota Corolla 2012, ₦4,500,000 negotiable'],
            'phone model' => ['iPhone 13 Pro Max 256GB, battery health 89%'],
            'laptop specs' => ['HP 250 G8 laptop, 8GB RAM, 512GB SSD'],
            'opening hours' => ['Open 8am to 6pm, Monday to Saturday'],
            'address' => ['Plot 23, Okumagba Avenue, Warri'],
            'order and date' => ['Order #12345 ready for pickup on 12/05/2026'],
            'number words in a sentence' => ['One bag of rice and two cartons of noodles'],
            'sizes' => ['Size 42 or 43 available'],
            'the word bank alone' => ['Closed on bank holidays'],
            'Igbo sentence' => ['Ọ dị mma, ọ bụ ezigbo ihe. Bịa lee ya.'],
            'the word transfer with a price' => ['Price 150,000. Payment by transfer inside the app.'],
        ];
    }

    #[DataProvider('benign')]
    public function test_ordinary_listing_text_is_allowed(string $text): void
    {
        $result = $this->guard->scan($text);

        $this->assertSame(ScanVerdict::Allow, $result->verdict, "Expected allow for: {$text} (got ".implode(', ', $result->reasons).')');
    }

    public function test_several_fields_return_the_strictest_result(): void
    {
        $result = $this->guard->scanFields([
            'title' => 'Fresh tomatoes',
            'description' => 'Chat me on WhatsApp',
            'note' => null,
        ]);

        $this->assertSame(ScanVerdict::Hold, $result->verdict);
        $this->assertSame(['social_app', 'contact_phrase'], $result->reasons);
    }
}
