<?php

use App\Models\NotificationTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array LETTERS = [
        'bxdomains_ready' => ['{{ $domain }} is yours', 'Your domain **{{ $domain }}** is registered in your name.', 'Look after it', 'Tell me when a domain is registered'],
        'bxdomains_taken' => ['{{ $domain }} was taken', "Somebody else was faster with **{{ \$domain }}**. You have paid already, so choose another name with the same ending: it costs nothing more.\n\nIf you would rather have your money back, write to us.", 'Choose another name', 'Tell me when a domain was taken'],
        'bxdomains_code' => ['We need the code for {{ $domain }}', "To move **{{ \$domain }}** here, unlock it where it is now, get its transfer code there, and type it in on your page.\n\nNever send the code by mail.", 'Type in the code', 'Tell me when a code is needed for a domain'],
        'bxdomains_data' => ['Who does {{ $domain }} belong to?', 'We can register **{{ $domain }}** as soon as we know who it belongs to. Until then somebody else could take it.', 'Fill it in', 'Tell me when the owner of a domain is missing'],
    ];

    public function up(): void
    {
        // The words first: a shop with other columns stops here, before a table is made.
        foreach (self::LETTERS as $key => [$subject, $body, $button, $ask]) {
            NotificationTemplate::firstOrNew(['key' => $key])->forceFill(['subject' => $subject, 'body' => "# $subject\n\n$body\n\n<div class=\"action\">\n<a class=\"button button-blue\" href=\"{{ \$url }}\">\n$button\n</a>\n</div>", 'enabled' => true, 'mail_enabled' => 'choice_on', 'in_app_enabled' => 'choice_on', 'in_app_title' => $subject, 'in_app_body' => $button, 'in_app_url' => '{{ $url }}', 'edit_preference_message' => $ask])->save();
        }
        Schema::create('ext_bxdomains_endings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->nullable()->constrained('extensions')->nullOnDelete();
            $table->string('ending', 60)->unique();
            $table->foreignId('product_id')->nullable()->unique()->constrained('products')->nullOnDelete();
            $table->json('costs')->nullable();
            $table->boolean('is_on')->default(true);
            $table->boolean('is_first')->default(false);
            $table->boolean('moves')->default(true);
            $table->integer('sort')->default(0);
            $table->dateTime('seen_at')->nullable();
            $table->timestamps();
        });
        Schema::create('ext_bxdomains_names', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_id')->constrained('services')->cascadeOnDelete();
            $table->foreignId('server_id')->nullable()->constrained('extensions')->nullOnDelete();
            $table->string('name', 253)->index();
            $table->string('way', 8);
            $table->unsignedTinyInteger('years')->default(1);
            $table->string('state', 12)->index();
            $table->string('was', 12)->nullable();
            $table->string('note', 40)->nullable();
            $table->string('said', 300)->nullable();
            $table->text('code')->nullable();
            $table->json('hosts')->nullable();
            $table->boolean('locked')->nullable();
            $table->boolean('anyway')->default(false);
            $table->dateTime('seen_until')->nullable();
            $table->dateTime('seen_at')->nullable();
            $table->dateTime('sent_until')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->string('told', 12)->nullable();
            $table->dateTime('told_at')->nullable();
            $table->timestamps();
        });
        Schema::create('ext_bxdomains_people', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->text('data');
            $table->timestamps();
        });
        Schema::create('ext_bxdomains_handles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('server_id');
            $table->string('hash', 64);
            $table->string('handle', 190);
            $table->unique(['server_id', 'hash']);
        });
    }

    public function down(): void
    {
        foreach (['handles', 'people', 'names', 'endings'] as $one) {
            Schema::dropIfExists("ext_bxdomains_$one");
        }
        NotificationTemplate::whereIn('key', array_keys(self::LETTERS))->delete();
    }
};
