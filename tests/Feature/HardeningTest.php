<?php

namespace Tests\Feature;

use App\Events\OrderCancelled;
use App\Events\OrderCreated;
use App\Events\OrderStatusUpdated;
use App\Models\Category;
use App\Models\DiningTable;
use App\Models\Menu;
use App\Models\MenuOptionGroup;
use App\Models\Order;
use App\Models\User;
use App\Services\MidtransService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Uji keamanan Milestone 8: manipulasi harga, isolasi sesi, webhook palsu, akses per peran,
 * pembatasan percobaan, dan validasi masukan.
 */
class HardeningTest extends TestCase
{
    use RefreshDatabase;

    private DiningTable $table;

    private Menu $menu;

    private int $rare;

    private int $medium;

    private int $egg;

    private int $mushroom;

    private string $sess = 'sess_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        config(['midtrans.server_key' => 'SB-test-key']);

        $this->table = DiningTable::create(['table_number' => '1', 'table_token' => 'tok-meja-1', 'is_active' => true]);
        $category = Category::create(['name' => 'Main Course', 'sort_order' => 1]);
        $this->menu = Menu::create([
            'category_id' => $category->id, 'name' => 'Grilled Beef Steak', 'description' => 'x',
            'price' => 100000, 'is_active' => true, 'is_available' => true, 'supports_spicy_level' => false,
        ]);

        $matang = MenuOptionGroup::create(['menu_id' => $this->menu->id, 'name' => 'Tingkat Kematangan', 'selection_type' => 'single', 'is_required' => true, 'sort_order' => 1]);
        $this->rare = $matang->values()->create(['label' => 'Rare', 'extra_price' => 0, 'sort_order' => 1])->id;
        $this->medium = $matang->values()->create(['label' => 'Medium', 'extra_price' => 0, 'sort_order' => 2])->id;

        $addon = MenuOptionGroup::create(['menu_id' => $this->menu->id, 'name' => 'Add-on', 'selection_type' => 'multiple', 'is_required' => false, 'sort_order' => 2]);
        $this->egg = $addon->values()->create(['label' => 'Egg', 'extra_price' => 8000, 'sort_order' => 1])->id;
        $this->mushroom = $addon->values()->create(['label' => 'Mushroom Sauce', 'extra_price' => 8000, 'sort_order' => 2])->id;
    }

    // ---------- helpers ----------

    private function mockSnap(): void
    {
        $this->partialMock(MidtransService::class, fn ($m) => $m->shouldReceive('createSnapToken')->andReturn('snap-token-test'));
    }

    private function pesan(array $item = [], array $over = [])
    {
        $payload = array_merge([
            'table_token' => 'tok-meja-1',
            'session_token' => $this->sess,
            'customer_name' => 'Budi',
            'items' => [array_merge(['menu_id' => $this->menu->id, 'qty' => 1, 'option_value_ids' => [$this->rare]], $item)],
        ], $over);

        return $this->postJson('/api/orders', $payload);
    }

    private function buatOrder(array $over = []): Order
    {
        return Order::create(array_merge([
            'table_id' => $this->table->id, 'session_token' => $this->sess, 'customer_name' => 'Budi',
            'payment_status' => 'menunggu_pembayaran', 'kitchen_status' => 'diterima_dapur', 'total_price' => 133000,
        ], $over));
    }

    private function webhook(Order $order, array $over = [])
    {
        $p = array_merge([
            'order_id' => $order->id, 'status_code' => '200', 'gross_amount' => '133000.00',
            'transaction_status' => 'settlement', 'fraud_status' => 'accept',
        ], $over);
        $p['signature_key'] = $over['signature_key'] ?? hash('sha512', $p['order_id'].$p['status_code'].$p['gross_amount'].'SB-test-key');

        return $this->postJson('/api/payments/midtrans/callback', $p);
    }

    private function user(string $role): User
    {
        return User::create(['name' => ucfirst($role), 'email' => "$role@test.test", 'password' => bcrypt('password-benar'), 'role' => $role]);
    }

    // ---------- harga & validasi pesanan ----------

    public function test_harga_dari_client_diabaikan_dan_dihitung_ulang_di_server(): void
    {
        $this->mockSnap();

        $res = $this->pesan(['price' => 1, 'subtotal' => 1, 'option_value_ids' => [$this->rare, $this->egg]], ['total_price' => 1]);

        $res->assertCreated();
        $this->assertEquals(108000, (float) $res->json('total_price'));
    }

    public function test_opsi_milik_menu_lain_atau_palsu_ditolak(): void
    {
        $this->mockSnap();

        $this->pesan(['option_value_ids' => [$this->rare, 999999]])->assertStatus(422);
    }

    public function test_opsi_wajib_yang_belum_dipilih_ditolak(): void
    {
        $this->mockSnap();

        $this->pesan(['option_value_ids' => [$this->egg]])->assertStatus(422);
    }

    public function test_grup_pilih_satu_tidak_boleh_dua_pilihan(): void
    {
        $this->mockSnap();

        $this->pesan(['option_value_ids' => [$this->rare, $this->medium]])->assertStatus(422);
    }

    public function test_jumlah_berlebihan_ditolak(): void
    {
        $this->mockSnap();

        $this->pesan(['qty' => 100])->assertStatus(422);
        $this->pesan(['qty' => 99])->assertCreated();
    }

    public function test_terlalu_banyak_item_ditolak(): void
    {
        $this->mockSnap();
        $item = ['menu_id' => $this->menu->id, 'qty' => 1, 'option_value_ids' => [$this->rare]];

        $this->pesan([], ['items' => array_fill(0, 31, $item)])->assertStatus(422);
    }

    public function test_session_token_pendek_ditolak(): void
    {
        $this->mockSnap();

        $this->pesan([], ['session_token' => 'abc'])->assertStatus(422);
    }

    public function test_meja_tidak_aktif_atau_token_salah_ditolak(): void
    {
        $this->mockSnap();

        $this->pesan([], ['table_token' => 'token-ngawur'])->assertStatus(404);
        $this->table->update(['is_active' => false]);
        $this->pesan()->assertStatus(404);
    }

    public function test_gagal_membuat_token_pembayaran_tidak_meninggalkan_order_yatim(): void
    {
        $this->partialMock(MidtransService::class, fn ($m) => $m->shouldReceive('createSnapToken')->andThrow(new \RuntimeException('Midtrans down')));

        $this->pesan()->assertStatus(502);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_pembuatan_pesanan_dibatasi_per_sesi_bukan_per_ip(): void
    {
        $this->mockSnap();

        for ($i = 0; $i < 4; $i++) {
            $this->pesan()->assertCreated();
        }
        $this->pesan()->assertStatus(429); // sesi yang sama kena batas

        // pelanggan lain (sesi lain) dari alamat IP yang sama tetap boleh memesan
        $this->pesan([], ['session_token' => 'sess_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'])->assertCreated();
    }

    // ---------- isolasi sesi ----------

    public function test_pelanggan_tidak_bisa_melihat_pesanan_sesi_lain(): void
    {
        $order = $this->buatOrder();

        $this->getJson("/api/orders/{$order->id}?session_token=sess_orang_lain_xxxxxxxxxxxxxxxxxxxx")->assertForbidden();
        $this->getJson("/api/orders/{$order->id}?session_token={$this->sess}")->assertOk();

        $daftar = $this->getJson('/api/orders?session_token=sess_orang_lain_xxxxxxxxxxxxxxxxxxxx');
        $daftar->assertOk();
        $this->assertCount(0, $daftar->json());
    }

    public function test_sync_pembayaran_hanya_untuk_pemilik_sesi(): void
    {
        $order = $this->buatOrder();

        $this->postJson("/api/orders/{$order->id}/sync-payment", ['session_token' => 'sess_orang_lain_xxxxxxxxxxxxxxxxxxxx'])->assertForbidden();
    }

    public function test_data_internal_tidak_bocor_ke_pelanggan(): void
    {
        $order = $this->buatOrder(['midtrans_order_id' => 'x', 'cancelled_by' => $this->user('admin')->id]);

        $res = $this->getJson("/api/orders?session_token={$this->sess}");

        $res->assertOk();
        $res->assertJsonMissingPath('0.cancelled_by');
        $res->assertJsonMissingPath('0.midtrans_order_id');
        $res->assertJsonPath('0.id', $order->id);
    }

    // ---------- webhook ----------

    public function test_webhook_dengan_signature_palsu_ditolak_dan_order_tidak_berubah(): void
    {
        Event::fake([OrderCreated::class]);
        $order = $this->buatOrder();

        $this->webhook($order, ['signature_key' => 'palsu'])->assertStatus(403);

        $this->assertSame('menunggu_pembayaran', $order->fresh()->payment_status);
        Event::assertNotDispatched(OrderCreated::class);
        $this->assertDatabaseHas('payment_webhook_logs', ['order_id' => $order->id, 'signature_valid' => false]);
    }

    public function test_webhook_valid_melunasi_order_dan_idempoten(): void
    {
        Event::fake([OrderCreated::class]);
        $order = $this->buatOrder();

        $this->webhook($order)->assertOk();
        $this->webhook($order)->assertOk(); // dikirim dua kali

        $this->assertSame('success', $order->fresh()->payment_status);
        Event::assertDispatchedTimes(OrderCreated::class, 1);
    }

    public function test_webhook_dengan_nominal_tidak_cocok_ditolak(): void
    {
        Event::fake([OrderCreated::class]);
        $order = $this->buatOrder();

        $this->webhook($order, ['gross_amount' => '1000.00'])->assertStatus(422);

        $this->assertSame('menunggu_pembayaran', $order->fresh()->payment_status);
        Event::assertNotDispatched(OrderCreated::class);
    }

    public function test_order_yang_sudah_dibatalkan_tidak_dikirim_ke_dapur_walau_dibayar(): void
    {
        Event::fake([OrderCreated::class]);
        $order = $this->buatOrder(['cancelled_at' => now()]);

        $this->webhook($order)->assertOk();

        $this->assertSame('success', $order->fresh()->payment_status);
        Event::assertNotDispatched(OrderCreated::class);
    }

    // ---------- akses per peran & login ----------

    public function test_matriks_akses_per_peran(): void
    {
        $this->getJson('/api/admin/dashboard')->assertUnauthorized();
        $this->getJson('/api/kitchen/orders')->assertUnauthorized();

        Sanctum::actingAs($this->user('kitchen'));
        $this->getJson('/api/admin/dashboard')->assertForbidden();
        $this->getJson('/api/kitchen/orders')->assertOk();
    }

    public function test_admin_tidak_bisa_memakai_endpoint_dapur(): void
    {
        Sanctum::actingAs($this->user('admin'));

        $this->getJson('/api/admin/dashboard')->assertOk();
        $this->getJson('/api/kitchen/orders')->assertForbidden();
    }

    public function test_login_dibatasi_agar_password_tidak_bisa_ditebak(): void
    {
        $this->user('admin');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['email' => 'admin@test.test', 'password' => 'salah'])->assertStatus(422);
        }
        $this->postJson('/api/auth/login', ['email' => 'admin@test.test', 'password' => 'salah'])->assertStatus(429);
        // setelah dibatasi, password yang benar pun ditahan sampai jeda berakhir
        $this->postJson('/api/auth/login', ['email' => 'admin@test.test', 'password' => 'password-benar'])->assertStatus(429);
    }

    public function test_login_benar_berhasil(): void
    {
        $this->user('admin');

        $this->postJson('/api/auth/login', ['email' => 'admin@test.test', 'password' => 'password-benar'])
            ->assertOk()->assertJsonPath('user.role', 'admin');
    }

    // ---------- dapur ----------

    public function test_dapur_hanya_boleh_mengikuti_alur_status(): void
    {
        Event::fake([OrderStatusUpdated::class]);
        Sanctum::actingAs($this->user('kitchen'));
        $order = $this->buatOrder(['payment_status' => 'success']);
        $url = "/api/kitchen/orders/{$order->id}/status";

        $this->patchJson($url, ['kitchen_status' => 'selesai'])->assertStatus(422); // melompat
        $this->patchJson($url, ['kitchen_status' => 'diproses'])->assertOk();
        $this->patchJson($url, ['kitchen_status' => 'diproses'])->assertOk(); // ketuk ganda: tidak error
        $this->patchJson($url, ['kitchen_status' => 'siap_disajikan'])->assertOk();
        $this->patchJson($url, ['kitchen_status' => 'selesai'])->assertOk();
        $this->patchJson($url, ['kitchen_status' => 'siap_disajikan'])->assertOk(); // koreksi salah ketuk
        $this->patchJson($url, ['kitchen_status' => 'diterima_dapur'])->assertStatus(422);

        // ketuk ganda tidak menambah event/log
        Event::assertDispatchedTimes(OrderStatusUpdated::class, 4);
        $this->assertSame(4, $order->statusLogs()->count());
    }

    public function test_dapur_tidak_bisa_mengubah_order_belum_lunas_atau_dibatalkan(): void
    {
        Sanctum::actingAs($this->user('kitchen'));
        $belum = $this->buatOrder();
        $batal = $this->buatOrder(['payment_status' => 'success', 'cancelled_at' => now()]);

        $this->patchJson("/api/kitchen/orders/{$belum->id}/status", ['kitchen_status' => 'diproses'])->assertStatus(422);
        $this->patchJson("/api/kitchen/orders/{$batal->id}/status", ['kitchen_status' => 'diproses'])->assertStatus(422);
    }

    public function test_dapur_membatalkan_dengan_alasan_dan_event_terkirim(): void
    {
        Event::fake([OrderStatusUpdated::class, OrderCancelled::class]);
        Sanctum::actingAs($this->user('kitchen'));
        $order = $this->buatOrder(['payment_status' => 'success']);

        $this->patchJson("/api/kitchen/orders/{$order->id}/cancel", [])->assertStatus(422); // alasan wajib
        $this->patchJson("/api/kitchen/orders/{$order->id}/cancel", ['reason' => 'Bahan habis'])->assertOk();

        $this->assertNotNull($order->fresh()->cancelled_at);
        Event::assertDispatched(OrderStatusUpdated::class);
        Event::assertDispatched(OrderCancelled::class);
    }

    public function test_filter_tanggal_riwayat_divalidasi(): void
    {
        Sanctum::actingAs($this->user('kitchen'));

        $this->getJson('/api/kitchen/orders/history?date=bukan-tanggal')->assertStatus(422);
        $this->getJson('/api/kitchen/orders/history?date=2026-11-19')->assertOk();
        $this->getJson('/api/kitchen/orders/history?date=all')->assertOk();
        $this->getJson('/api/kitchen/orders/history')->assertOk();
    }

    // ---------- admin: foto & menu ----------

    public function test_file_bukan_gambar_ditolak_saat_unggah_foto_menu(): void
    {
        Sanctum::actingAs($this->user('admin'));
        // File sungguhan (bukan UploadedFile::fake(), yang menebak tipe dari nama file): isinya skrip PHP berekstensi .jpg.
        $tmp = tempnam(sys_get_temp_dir(), 'shell');
        file_put_contents($tmp, '<?php system($_GET["c"]); ?>');
        $palsu = new UploadedFile($tmp, 'shell.jpg', 'image/jpeg', null, true);

        $this->post("/api/admin/menus/{$this->menu->id}/image", ['image' => $palsu], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertNull($this->menu->fresh()->image_url);
    }

    public function test_image_url_tidak_bisa_diisi_manual_lewat_update_menu(): void
    {
        Sanctum::actingAs($this->user('admin'));

        $this->putJson("/api/admin/menus/{$this->menu->id}", ['name' => 'Steak Baru', 'image_url' => 'http://situs-lain.test/x.png'])->assertOk();

        $this->assertSame('Steak Baru', $this->menu->fresh()->name);
        $this->assertNull($this->menu->fresh()->image_url);
    }
}
