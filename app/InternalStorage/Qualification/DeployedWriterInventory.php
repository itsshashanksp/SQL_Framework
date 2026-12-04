<?php

require_once dirname(__DIR__).'/Maintenance/StandaloneWriterDrainEvidence.php';

final class DeployedWriterInventory
{
    public const REQUIRED_FIELDS=['owner','entryPoint','processIdentity','storageIdentity','admissionParticipant',
        'maintenanceBehavior','lifecycleHandling','restartBehavior','evidenceReference'];

    /** Every deployed writer must be attributable, observable, and maintenance-aware. */
    public function audit(array$declarations):array
    {
        $required=StandaloneWriterDrainEvidence::WORKER_CLASSES;$unknown=array_values(array_diff(array_keys($declarations),$required));
        $missing=array_values(array_diff($required,array_keys($declarations)));$invalid=[];
        foreach($declarations as$class=>$value){
            if(!is_array($value)){$invalid[]=$class;continue;}
            foreach(self::REQUIRED_FIELDS as$field){
                $fieldValid=$field==='admissionParticipant'
                    ?($value[$field]??null)===true
                    :is_string($value[$field]??null)&&trim($value[$field])!=='';
                if(!$fieldValid){$invalid[]=$class;break;}
            }
        }
        sort($unknown);sort($missing);sort($invalid);
        return['complete'=>$unknown===[]&&$missing===[]&&$invalid===[],'required'=>$required,
            'requiredFields'=>self::REQUIRED_FIELDS,'unknown'=>$unknown,'missing'=>$missing,'invalid'=>$invalid,
            'writerExclusionProven'=>false];
    }
}
