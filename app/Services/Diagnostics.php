<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{Database,Validator,AppException};

class Diagnostics
{
    public function check(string $hostname,array $options=[]):array
    {
        $hostname=Validator::hostname($hostname);
        $forced=$options['_connect_ips']??null;
        $all=!empty($options['_require_all']);
        $target=Validator::hostname($options['_connect_hostname']??$hostname);
        $options=DomainConfig::checkOptions($options);
        $addresses=$forced??$this->resolve($target);
        $ips=array_values(array_unique(array_map(Validator::publicIp(...),$addresses)));
        if(!$ips){throw new AppException('业务域名尚未解析到可用公网地址',503,'dns_pending');}

        $attempts=$failed=[];
        foreach(array_slice($ips,0,$all?10:4) as $ip){
            $row=$this->attempt($hostname,$ip,$options,false);
            $attempts[]=$row;
            if(!$row['success']){$failed[$ip]=$row;}
            elseif(!$all){$failed=[];break;}
        }
        // Try other resolved addresses before spending one bounded retry.
        // Never retry a received HTTP response, invalid certificate or content.
        if($failed&&(!$all||count($failed)===1)){
            foreach($failed as $ip=>$failure){
                if(!$failure['retryable']){continue;}
                $row=$this->attempt($hostname,$ip,$options,true);
                $attempts[]=$row;
                if($row['success']){$failed=[];}else{$failed[$ip]=$row;}
                break;
            }
        }
        $summary=$failed?reset($failed):end($attempts);
        return $summary+['transient'=>!empty($failed)&&!array_filter($failed,fn($row)=>!$row['retryable']),'results'=>$attempts,'connect_hostname'=>$target,'all_selected_ips_checked'=>$all];
    }

    protected function resolve(string $target):array
    {
        $records=@dns_get_record($target,DNS_A|DNS_AAAA);
        if($records===false){throw new AppException('DNS 查询失败，请检查面板服务器的解析服务',503,'dns_pending');}
        $ips=[];
        foreach($records as $r){
            $ip=$r['ip']??$r['ipv6']??null;
            if($ip!==null){$ips[]=$ip;}
        }
        return $ips;
    }

    private static function timeout(array $options,bool $retry):int
    {
        return $retry?min(6,$options['timeout_seconds']):$options['timeout_seconds'];
    }

    protected function transfer(string $hostname,string $ip,array $options,bool $retry):array
    {
        $curl=curl_init('https://'.$hostname.$options['path']);
        $bytes=0;$body='';$ray=null;$headers=false;$received=false;
        curl_setopt_array($curl,[
            CURLOPT_RETURNTRANSFER=>false,CURLOPT_CONNECTTIMEOUT=>$retry?3:6,CURLOPT_TIMEOUT=>self::timeout($options,$retry),
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_RESOLVE=>[$hostname.':443:'.(str_contains($ip,':')?'['.$ip.']':$ip)],
            CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$ray,&$headers,&$received):int{
                $received=true;
                if(str_starts_with($line,'HTTP/')){$ray=null;$headers=false;}
                elseif(trim($line)===''){$headers=true;}
                elseif(preg_match('/^cf-ray:\s*([a-f0-9]{8,32}(?:-[a-z0-9]{3,8})?)\s*$/iD',$line,$match)){$ray=$match[1];}
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function($handle,string $data)use(&$bytes,&$body,$options):int{
                $bytes+=strlen($data);
                if($bytes>1048576){return 0;}
                if($options['keyword']!==''){$body.=$data;}
                return strlen($data);
            },
            CURLOPT_USERAGENT=>'Cloudflare-SaaS-Panel/0.1'
        ]);
        $ok=curl_exec($curl);
        $info=curl_getinfo($curl);
        $tls=curl_getinfo($curl,CURLINFO_APPCONNECT_TIME);
        $errno=curl_errno($curl);
        return ['ok'=>$ok!==false,'cf_ray'=>$ray,'headers_received'=>$received,'headers_complete'=>$headers,'curl_errno'=>$errno,'http_status'=>(int)$info['http_code'],
            'connect_ms'=>round($info['connect_time']*1000,2),'tls_ms'=>round($tls*1000,2),
            'ttfb_ms'=>round($info['starttransfer_time']*1000,2),'total_ms'=>round($info['total_time']*1000,2),
            'too_large'=>$bytes>1048576,'keyword_matched'=>$options['keyword']===''?null:str_contains($body,$options['keyword'])];
    }

    private function attempt(string $hostname,string $ip,array $options,bool $retry):array
    {
        $result=$this->transfer($hostname,$ip,$options,$retry);
        $status=$result['http_status'];$errno=$result['curl_errno'];
        // STARTTRANSFER_TIME can equal the timeout even when connect and TLS
        // never completed. Only an HTTP status or a header callback is evidence.
        $received=$status>0||!empty($result['headers_received'])||!empty($result['headers_complete']);
        if(!$received){$result['ttfb_ms']=0;}
        [$code,$message]=match(true){
            $result['too_large']=>['response_too_large','HTTPS 响应正文超过 1 MiB 检查上限'],
            $errno===28&&$status>=200&&($result['headers_complete']??true)=>['body_timeout','已收到 HTTP 响应，读取正文超时'],
            $errno===28&&$received=>['header_timeout','读取 HTTP 响应头超时'],
            $errno===28&&$result['tls_ms']>0=>['response_timeout','TLS 已连接，等待 HTTP 首字节超时'],
            $errno===28&&$result['connect_ms']>0=>['tls_timeout','TLS 握手超时'],
            $errno===28=>['connect_timeout','连接入口超时'],
            $errno===6=>['dns_failed','HTTPS 检查无法解析目标地址'],
            $errno===7=>['connect_failed','无法连接入口的 443 端口'],
            in_array($errno,[51,60,77,83,90,91],true)=>['certificate_failed','TLS 证书或信任链校验失败'],
            $errno===35=>['tls_failed','TLS 握手失败'],
            $errno===52=>['empty_response','对端未返回 HTTP 响应即关闭连接'],
            $errno===55=>['send_failed','发送 HTTPS 请求失败'],
            $errno===56=>['receive_failed','接收 HTTPS 数据失败，连接可能已中断'],
            $errno!==0||!$result['ok']||!$status=>['transfer_failed','HTTPS 数据传输失败'],
            !in_array($status,$options['statuses'],true)=>['http_status','HTTP 状态码不符合预期'],
            $result['keyword_matched']===false=>['keyword_mismatch','响应正文未匹配预期关键字'],
            default=>[null,null],
        };
        $phase=match($code){
            'connect_timeout','connect_failed'=>'connect',
            'tls_timeout','tls_failed','certificate_failed'=>'tls',
            'dns_failed'=>'dns','response_timeout','empty_response'=>'first_byte',
            'header_timeout'=>'headers','body_timeout','response_too_large'=>'body',
            'http_status'=>'http','keyword_mismatch'=>'content',null=>'complete',default=>'transfer',
        };
        unset($result['ok'],$result['too_large'],$result['headers_complete']);
        return $result+['phase'=>$phase,'timeout_seconds'=>self::timeout($options,$retry),'hostname'=>$hostname,'ip'=>$ip,'path'=>explode('?',$options['path'],2)[0],
            'checked_at'=>gmdate('c'),'source'=>'面板服务器','content_assertion'=>$options['keyword']!=='',
            'success'=>$code===null,'failure_code'=>$code,'error'=>$message,'retry'=>$retry,
            'retryable'=>!$received&&in_array($errno,[7,16,28,35,52,55,56,92],true)];
    }

    /** Keep the most recent failure even if a fallback address, retry or rollback succeeds. */
    public function checkForJob(Database $db,array $domain,array $job,array $config):array
    {
        try{
            $result=$this->check($domain['hostname'],self::forConfig($config));
        }catch(AppException $e){
            if($e->errorCode!=='dns_pending'){throw $e;}
            $result=['success'=>false,'phase'=>'dns','failure_code'=>'dns_pending','error'=>$e->getMessage(),'checked_at'=>gmdate('c')];
            $db->run('UPDATE domains SET diagnostic_json=? WHERE id=?',[Validator::json($result),$domain['id']]);
            $this->remember($db,$job,[$result]);
            throw $e;
        }
        $this->remember($db,$job,$result['results']??[$result]);
        return $result;
    }

    private function remember(Database $db,array $job,array $attempts):void
    {
        $context=JobPolicy::context($db->one('SELECT context_json FROM jobs WHERE id=?',[$job['id']]));
        $allowed=array_flip(['success','phase','failure_code','error','curl_errno','http_status','connect_ms','headers_received','retryable',
            'tls_ms','ttfb_ms','total_ms','timeout_seconds','cf_ray','checked_at','retry']);
        foreach($attempts as $index=>$attempt){
            $safe=['stage'=>$job['stage'],'attempt'=>$index+1]+array_intersect_key($attempt,$allowed);
            $context['https_attempts'][]=$safe;
            if(!empty($safe['failure_code'])){$context['last_https_failure']=$safe;}
        }
        $context['https_attempts']=array_slice($context['https_attempts']??[],-32);
        $db->run('UPDATE jobs SET context_json=? WHERE id=?',[Validator::json($context),$job['id']]);
    }
    public static function forConfig(array $config):array
    {
        $options=$config['check'];
        if (!DnsMode::preferred($config)) {
            if (DnsMode::of($config)==='dns_only') { if(!empty($config['origin']['source_ip'])){$options['_connect_ips']=[$config['origin']['source_ip']];}else{$options['_connect_hostname']=$config['origin']['source_hostname'];}$options['_require_all']=true; }
            return $options;
        }
        if ($config['entry']['kind']==='ip') { $options['_connect_ips']=json_decode($config['entry']['targets'],true);$options['_require_all']=true; }
        else { $options['_connect_hostname']=$config['entry']['hostname']??($config['entry']['kind']==='standard'?$config['profile']['cname_target']:(json_decode($config['entry']['targets'],true)[0])); }
        return $options;
    }
    public static function matchesResponse(int $status,string $body,array $options):bool
    {
        $options=DomainConfig::checkOptions($options);
        return in_array($status,$options['statuses'],true)&&($options['keyword']===''||str_contains($body,$options['keyword']));
    }
}
