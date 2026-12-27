<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
namespace Panel\Services;

use Panel\Core\{AppException,Validator};

/** One DNS snapshot must come from one consistent pass through the provider's pages. */
final class DnsPages
{
    public const SIZE=100;
    public const RETRY_DELAYS=[1,2];
    public const INCONSISTENT='dns_page_inconsistent';

    private static function inconsistent():never
    {
        throw new AppException('Cloudflare DNS 分页数据不一致，已保留上次完整列表',503,self::INCONSISTENT);
    }

    /** @return array{0:array,1:bool} Normalized snapshot so far and whether the last page was reached. */
    public static function append(array $previous,array $response,int $page,array &$metadata):array
    {
        $rows=$response['result']??null;
        $info=$response['result_info']??[];
        if(!is_array($rows)||!array_is_list($rows)||!is_array($info)){self::inconsistent();}
        foreach(['page','count','per_page','total_count','total_pages'] as $field){
            if(!array_key_exists($field,$info)){continue;}
            $v=$info[$field];
            if(!(is_int($v)||is_string($v)&&ctype_digit($v))||(int)$v<0){self::inconsistent();}
            $info[$field]=(int)$v;
        }
        foreach(['per_page','total_count','total_pages'] as $field){
            if(!isset($info[$field])){continue;}
            if(isset($metadata[$field])&&$metadata[$field]!==$info[$field]){self::inconsistent();}
            $metadata[$field]=$info[$field];
        }
        $count=count($rows);$received=count($previous)+$count;
        $size=$metadata['per_page']??self::SIZE;
        $pages=$metadata['total_pages']??null;
        $total=$metadata['total_count']??null;
        if($received>50000||$page>1000){throw new AppException('DNS 列表超过读取上限，保留上次完整结果',422,'inventory_limit');}
        if(($info['page']??$page)!==$page||($info['count']??$count)!==$count||$size<1||$count>$size
            ||($pages!==null&&($page>max(1,$pages)||(!$pages&&$received)))
            ||($total!==null&&$received>$total)){self::inconsistent();}
        $done=$pages!==null?$page===max(1,$pages):($total!==null?$received===$total:$count<$size);
        if(($count===0&&$page>1&&($pages!==null||$total!==null))
            ||(!$done&&(!$count||$page>=1000))||($total!==null&&$done!==($received===$total))
            ||(isset($metadata['per_page'])&&!$done&&$count!==$size)){self::inconsistent();}

        $seen=array_fill_keys(array_column($previous,'id'),true);
        foreach($rows as $row){
            $id=$row['id']??null;
            if(!is_string($id)||trim($id)===''||$id==='0'||isset($seen[$id])||!is_string($row['type']??null)||trim($row['type'])===''
                ||!is_string($row['name']??null)||rtrim(trim($row['name']),'.')===''){self::inconsistent();}
            $seen[$id]=true;
        }
        $merged=array_merge($previous,ObservedDns::records($rows));
        if(strlen(Validator::json($merged))>8000000){throw new AppException('DNS 列表超过读取上限，保留上次完整结果',422,'inventory_limit');}
        return [$merged,$done];
    }
}
