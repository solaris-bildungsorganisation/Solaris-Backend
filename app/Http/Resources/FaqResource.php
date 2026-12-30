<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FaqResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $locale = $request->getPreferredLanguage(['ar', 'en', 'de'])
            ?? config('app.fallback_locale', 'en');

        if (! in_array($locale, ['ar', 'en', 'de'], true)) {
            $locale = 'en';
        }

        return [
            'uuid' => $this->uuid,
            'question' => $this->getTranslation('question', $locale),
            'answer' => $this->getTranslation('answer', $locale),
            'locale' => $locale,
            'category' => $this->category,
        ];
    }
}
