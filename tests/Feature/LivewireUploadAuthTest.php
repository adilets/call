<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class LivewireUploadAuthTest extends TestCase
{
    use RefreshDatabase;

    private function upload()
    {
        $url = URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5));

        return $this->post($url, ['files' => [UploadedFile::fake()->create('products.csv', 1, 'text/csv')]], ['Accept' => 'application/json']);
    }

    public function test_guest_cannot_upload_even_with_a_signed_url(): void
    {
        Storage::fake('tmp-for-tests');

        $this->upload()->assertUnauthorized();

        $this->assertSame([], Storage::disk('tmp-for-tests')->allFiles());
    }

    public function test_logged_in_user_can_upload(): void
    {
        Storage::fake('tmp-for-tests');
        $this->actingAs(User::factory()->create());

        $this->upload()->assertOk()->assertJsonStructure(['paths']);
    }
}
