<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Video extends Model
{
    protected $fillable = [
        'titulo',
        'descricao',
        'youtube_url',
        'youtube_id',
        'local',
        'ordem',
        'ativo',
    ];

    protected $casts = [
        'ativo' => 'boolean',
        'ordem' => 'integer',
    ];

    public function getEmbedUrlAttribute(): string
    {
        return 'https://www.youtube.com/embed/' . $this->youtube_id;
    }

    public function getThumbnailUrlAttribute(): string
    {
        return 'https://i.ytimg.com/vi/' . $this->youtube_id . '/hqdefault.jpg';
    }

    /**
     * Extrai o ID do video de qualquer formato comum do YouTube.
     * Aceita: youtube.com/watch?v=XXX, youtu.be/XXX, youtube.com/embed/XXX,
     * youtube.com/shorts/XXX, ou apenas o ID puro (11 chars).
     */
    public static function extrairYoutubeId(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') return null;
        if (preg_match('/^[a-zA-Z0-9_-]{11}$/', $url)) return $url;

        $patterns = [
            '~youtube\.com/watch\?(?:[^&]+&)*v=([a-zA-Z0-9_-]{11})~i',
            '~youtu\.be/([a-zA-Z0-9_-]{11})~i',
            '~youtube\.com/embed/([a-zA-Z0-9_-]{11})~i',
            '~youtube\.com/shorts/([a-zA-Z0-9_-]{11})~i',
            '~youtube\.com/v/([a-zA-Z0-9_-]{11})~i',
        ];
        foreach ($patterns as $rx) {
            if (preg_match($rx, $url, $m)) return $m[1];
        }
        return null;
    }
}
