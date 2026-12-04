<?php

require_once dirname(__DIR__) . '/InternalStorageException.php';

/** Strict flat control-document decoder with duplicate-field rejection. */
final class AuthenticatedControlDocument
{
    public static function decode(string $json,string $malformedReason,string $ambiguousReason): array
    {
        if($json===''||str_contains($json,"\0"))throw new InternalStorageException($malformedReason);
        if(preg_match_all('/"((?:\\\\.|[^"\\\\])*)"\s*:/u',$json,$matches)===false)throw new InternalStorageException($malformedReason);
        $seen=[];
        foreach($matches[1] as $encoded){
            try{$field=json_decode('"'.$encoded.'"',true,2,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new InternalStorageException($malformedReason,$e);}
            if(!is_string($field)||isset($seen[$field]))throw new InternalStorageException($ambiguousReason);
            $seen[$field]=true;
        }
        try{$value=json_decode($json,true,32,JSON_THROW_ON_ERROR);}catch(Throwable $e){throw new InternalStorageException($malformedReason,$e);}
        if(!is_array($value)||array_is_list($value))throw new InternalStorageException($malformedReason);
        return $value;
    }
}
