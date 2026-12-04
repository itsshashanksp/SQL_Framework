<?php

require_once __DIR__ . '/ProtocolEnvelope.php';

final class ProtocolCodecLimits
{
    public function __construct(
        public readonly int $maximumRequestBytes=65536,
        public readonly int $maximumResponseBytes=65536,
        public readonly int $maximumDepth=16,
        public readonly int $maximumStringBytes=4096,
        public readonly int $maximumCollectionItems=256
    ) {
        foreach(get_object_vars($this) as $value)if(!is_int($value)||$value<1)throw new InvalidArgumentException('Invalid protocol codec limits.');
    }
}

/** Canonical JSON codec with an independent parser so duplicate keys fail. */
final class CanonicalJsonCodec
{
    private string $input='';private int $position=0;private int $length=0;
    public function __construct(private readonly ProtocolCodecLimits $limits=new ProtocolCodecLimits()){}

    public function encodeRequest(DistributedStorageRequest $request):string
    {return $this->encode($request->toArray(),$this->limits->maximumRequestBytes);}
    public function decodeRequest(string $json):DistributedStorageRequest
    {
        $value=$this->decode($json,$this->limits->maximumRequestBytes);
        if(!is_array($value)||array_is_list($value))throw new DistributedProtocolException('request_schema_invalid',false,false);
        return DistributedStorageRequest::fromArray($value);
    }
    public function encodeResponse(DistributedStorageResponse $response):string
    {return $this->encode($response->toArray(),$this->limits->maximumResponseBytes);}
    public function decodeResponse(string $json):array
    {
        $value=$this->decode($json,$this->limits->maximumResponseBytes);
        if(!is_array($value)||array_is_list($value))throw new DistributedProtocolException('response_schema_invalid',false,false);
        return $value;
    }
    public function encodeValue(mixed $value,int $maximumBytes):string{return $this->encode($value,$maximumBytes);}

    private function encode(mixed $value,int $maximumBytes):string
    {
        $normalized=$this->normalize($value,0);
        try{$json=json_encode($normalized,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);}
        catch(JsonException $e){throw new DistributedProtocolException('json_encoding_invalid',false,false,$e);}
        if(strlen($json)>$maximumBytes)throw new DistributedProtocolException('message_size_exceeded',false,false);
        return $json;
    }
    private function decode(string $json,int $maximumBytes):mixed
    {
        if($json===''||strlen($json)>$maximumBytes)throw new DistributedProtocolException('message_size_exceeded',false,false);
        if(preg_match('//u',$json)!==1)throw new DistributedProtocolException('json_utf8_invalid',false,false);
        $this->input=$json;$this->position=0;$this->length=strlen($json);
        $value=$this->parseValue(0);$this->white();
        if($this->position!==$this->length)throw new DistributedProtocolException('json_syntax_invalid',false,false);
        return $value;
    }
    private function parseValue(int $depth):mixed
    {
        if($depth>$this->limits->maximumDepth)throw new DistributedProtocolException('json_depth_exceeded',false,false);
        $this->white();$char=$this->input[$this->position]??'';
        return match($char){'{'=>$this->parseObject($depth),'['=>$this->parseArray($depth),'"'=>$this->parseString(),
            't'=>$this->literal('true',true),'f'=>$this->literal('false',false),'n'=>$this->literal('null',null),
            default=>$this->parseInteger()};
    }
    private function parseObject(int $depth):array
    {
        $this->position++;$result=[];$seen=[];$count=0;$this->white();if(($this->input[$this->position]??'')==='}'){$this->position++;return [];}
        while(true){$this->white();if(($this->input[$this->position]??'')!=='"')throw new DistributedProtocolException('json_syntax_invalid',false,false);
            $key=$this->parseString();if(isset($seen[$key]))throw new DistributedProtocolException('json_duplicate_key',false,false);$seen[$key]=true;
            $this->white();if(($this->input[$this->position]??'')!==':')throw new DistributedProtocolException('json_syntax_invalid',false,false);$this->position++;
            $result[$key]=$this->parseValue($depth+1);if(++$count>$this->limits->maximumCollectionItems)throw new DistributedProtocolException('json_collection_exceeded',false,false);
            $this->white();$char=$this->input[$this->position]??'';if($char==='}'){$this->position++;break;}if($char!==',')throw new DistributedProtocolException('json_syntax_invalid',false,false);$this->position++;}
        return $result;
    }
    private function parseArray(int $depth):array
    {
        $this->position++;$result=[];$this->white();if(($this->input[$this->position]??'')===']'){$this->position++;return [];}
        while(true){$result[]=$this->parseValue($depth+1);if(count($result)>$this->limits->maximumCollectionItems)throw new DistributedProtocolException('json_collection_exceeded',false,false);
            $this->white();$char=$this->input[$this->position]??'';if($char===']'){$this->position++;break;}if($char!==',')throw new DistributedProtocolException('json_syntax_invalid',false,false);$this->position++;}
        return $result;
    }
    private function parseString():string
    {
        $start=$this->position++;$escaped=false;
        while($this->position<$this->length){$char=$this->input[$this->position++];if($escaped){$escaped=false;continue;}if($char==='\\'){$escaped=true;continue;}if($char==='"'){
                $token=substr($this->input,$start,$this->position-$start);try{$value=json_decode($token,true,4,JSON_THROW_ON_ERROR);}catch(JsonException $e){throw new DistributedProtocolException('json_string_invalid',false,false,$e);}
                if(!is_string($value)||strlen($value)>$this->limits->maximumStringBytes)throw new DistributedProtocolException('json_string_exceeded',false,false);return $value;}}
        throw new DistributedProtocolException('json_syntax_invalid',false,false);
    }
    private function parseInteger():int
    {
        $remaining=substr($this->input,$this->position);if(preg_match('/^-?(?:0|[1-9][0-9]*)/',$remaining,$match)!==1)throw new DistributedProtocolException('json_syntax_invalid',false,false);
        $this->position+=strlen($match[0]);$next=$this->input[$this->position]??'';if($next==='.'||$next==='e'||$next==='E')throw new DistributedProtocolException('json_number_unsupported',false,false);
        $value=filter_var($match[0],FILTER_VALIDATE_INT);if($value===false)throw new DistributedProtocolException('json_integer_out_of_range',false,false);return $value;
    }
    private function literal(string $literal,mixed $value):mixed
    {if(substr($this->input,$this->position,strlen($literal))!==$literal)throw new DistributedProtocolException('json_syntax_invalid',false,false);$this->position+=strlen($literal);return $value;}
    private function white():void{while($this->position<$this->length&&str_contains(" \t\r\n",$this->input[$this->position]))$this->position++;}
    private function normalize(mixed $value,int $depth):mixed
    {
        if($depth>$this->limits->maximumDepth)throw new DistributedProtocolException('json_depth_exceeded',false,false);
        if(is_string($value)){if(preg_match('//u',$value)!==1)throw new DistributedProtocolException('json_utf8_invalid',false,false);if(strlen($value)>$this->limits->maximumStringBytes)throw new DistributedProtocolException('json_string_exceeded',false,false);return $value;}
        if(is_int($value)||is_bool($value)||$value===null)return $value;
        if(!is_array($value))throw new DistributedProtocolException('json_type_unsupported',false,false);
        if(count($value)>$this->limits->maximumCollectionItems)throw new DistributedProtocolException('json_collection_exceeded',false,false);
        if(!array_is_list($value))ksort($value,SORT_STRING);foreach($value as $key=>$child){if(is_string($key)&&strlen($key)>$this->limits->maximumStringBytes)throw new DistributedProtocolException('json_string_exceeded',false,false);$value[$key]=$this->normalize($child,$depth+1);}return $value;
    }
}
