@csrf
<input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
@isset($document)<input type="hidden" name="revision" value="{{ $document->revision }}">@endisset
@isset($room)<input type="hidden" name="editor_room" value="{{ $room->public_id }}">@endisset
