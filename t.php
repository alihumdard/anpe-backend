<?php
// A fresh pending seeker, confirmed address, no card.
$region = App\Models\Region::where('code','niamey')->value('id');
$u = App\Models\User::create([
  'name'=>'Carte Testeur','email'=>'carte.test'.random_int(100,999).'@exemple.ne',
  'password'=>'Motdepasse1','role'=>'demandeur','statut'=>'en_attente','region_id'=>$region,
]);
$u->forceFill(['email_verified_at'=>now()])->save();
$s = App\Models\JobSeeker::create([
  'user_id'=>$u->id,
  'identifiant_anpe'=>'ANPE-NE-2026-'.str_pad((string)random_int(500000,599999),6,'0',STR_PAD_LEFT),
  'region_id'=>$region,'date_naissance'=>'1996-01-01','completude'=>20,
]);
echo 'seeker: '.$s->identifiant_anpe.PHP_EOL;
echo 'cards before: '.App\Models\AnpeCard::where('job_seeker_id',$s->id)->count().PHP_EOL;
