<?php

namespace Divoto\Lodestone\Chat;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/** @internal */
class ChatController
{
    public function ask(Request $request, string $index, ChatSearch $search, ExceptionHandler $errors): JsonResponse
    {
        abort_unless($search->allows($index), 404);
        $question = $request->validate(['question' => ['required', 'string', 'max:500']])['question'];

        try {
            return response()->json(['html' => view('lodestone::chat-results', ['results' => $search->search($index, $question), 'question' => $question])->render()]);
        } catch (Throwable $e) {
            $errors->report($e);

            return response()->json(['message' => 'Search is not available.'], 503);
        }
    }

    public function script(): BinaryFileResponse
    {
        return $this->asset('chat.js', 'text/javascript');
    }

    public function style(): BinaryFileResponse
    {
        return $this->asset('chat.css', 'text/css');
    }

    private function asset(string $file, string $type): BinaryFileResponse
    {
        // The address changes with the contents, see View\Chat::asset().
        return response()->file(__DIR__."/../../resources/dist/{$file}", [
            'Content-Type' => "{$type}; charset=utf-8",
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }
}
