<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/order_quote.php';require_once __DIR__.'/../lib/booking_reminders.php';
function assert_mail($condition,$message){if(!$condition)throw new RuntimeException($message);}
$q=mmb_order_quote(['package'=>'event','photo'=>'print700','microphone'=>2,'batteries'=>3,'backpack'=>1,'walls'=>1,'controller'=>1],'2030-01-11','2030-01-18','delivery_setup');
$b=['id'=>900,'customer_name'=>'Beispiel <script>alert(1)</script>','customer_email'=>'kunde@example.invalid','customer_phone'=>'+49 174 0000000','company_name'=>'Beispielfirma GmbH','billing_address_line1'=>'Rechnungsweg 1','billing_postal_code'=>'46485','billing_city'=>'Wesel','start_date'=>'2030-01-11','end_date'=>'2030-01-18','total_amount'=>$q['total'],'order'=>$q,'fulfillment_method'=>'delivery_setup','fulfillment_details'=>['company_name'=>'Eventfirma GmbH','contact_name'=>'Eventkontakt','address_line1'=>'Eventweg 2','postal_code'=>'46485','city'=>'Wesel','preferred_time'=>'14:30','meeting_point'=>'Seiteneingang'],'note'=>'Bitte kurz vorher melden.','verification_url'=>'https://firebrick-squirrel-568721.hostingersite.com/verify_booking_email.php?id=900&token='.str_repeat('a',64)];
foreach(['submission','internal','confirmed','updated','rejected','cancelled','alternative','reminder7','reminder3'] as $mode){$m=mmb_booking_message($b,$mode,['alternatives'=>['Marshall Bromley 750']]);foreach($q['items'] as $i)assert_mail(str_contains($m['text'],$i['label']),'Missing item '.$mode);foreach(['Beispielfirma','Eventfirma','14:30','Seiteneingang','Bitte kurz vorher melden.',mmb_mail_euro($q['total'])] as $v)assert_mail(str_contains($m['text'],$v),'Missing detail '.$v);assert_mail(!str_contains($m['html'],'<script>alert'),'HTML injection');assert_mail(str_contains($m['html'],'max-width:620px'),'Responsive shell missing');}
$ship=$b;$ship['fulfillment_method']='shipping';$m=mmb_booking_message($ship);assert_mail(!str_contains($m['text'],'14:30')&&!str_contains($m['text'],'Seiteneingang'),'Stale shipping timing');assert_mail(str_contains($m['text'],'Versandadresse'),'Shipping label');
$pickup=$b;$pickup['fulfillment_method']='pickup';$m=mmb_booking_message($pickup);assert_mail(!str_contains($m['text'],'Eventweg 2'),'Pickup destination leak');
$custom=mmb_booking_message($b,'updated',['custom_message'=>'Persönliche Nachricht','custom_subject'=>'Eigener Betreff']);assert_mail($custom['subject']==='Eigener Betreff'&&str_contains($custom['text'],'Aktueller gespeicherter Buchungsstand'),'Custom mail lost');
$broken=$b;unset($broken['order']);$broken['order_json']='"invalid scalar"';assert_mail(str_contains(mmb_booking_message($broken)['text'],'Ausstattung'),'Malformed legacy snapshot must remain readable');
$legacy=$b;unset($legacy['order']);$legacy['box_id']=3;assert_mail(str_contains(mmb_booking_message($legacy)['text'],'SOUNDBOKS 4'),'Legacy equipment missing');
$r=['id'=>1,'status'=>'confirmed','email_verified_at'=>'2029-01-01','customer_name'=>'Kunde','customer_email'=>'test@example.invalid','start_date'=>'2030-01-11','fulfillment_method'=>'pickup'];
assert_mail(mmb_reminder_kind($r,new DateTimeImmutable('2030-01-04T12:00:00+01:00'))==='reminder7','7-day schedule');assert_mail(mmb_reminder_kind($r,new DateTimeImmutable('2030-01-08T12:00:00+01:00'))==='reminder3','3-day schedule');assert_mail(mmb_reminder_kind($r,new DateTimeImmutable('2030-01-09'))===null,'No stale catchup');
foreach(['pending','cancelled','rejected'] as $status){$n=$r;$n['status']=$status;assert_mail(mmb_reminder_kind($n,new DateTimeImmutable('2030-01-04'))===null,'Unsafe status');}
$n=$r;$n['customer_name']='TEST Beispiel';assert_mail(mmb_reminder_kind($n,new DateTimeImmutable('2030-01-04'))===null,'Test reminder');$n=$r;$n['email_verified_at']=null;assert_mail(mmb_reminder_kind($n,new DateTimeImmutable('2030-01-04'))===null,'Unverified reminder');
$missing=false;try{mmb_reminder_service($r,[]);}catch(RuntimeException $e){$missing=true;}assert_mail($missing,'Missing info accepted');
if(getenv('MMB_PREVIEW_HTML')==='1')file_put_contents(__DIR__.'/communication-preview.html',mmb_booking_message($b,'submission')['html']);
$confirmed=mmb_booking_message($pickup,'confirmed');assert_mail(str_contains($confirmed['text'],'Kreuzstraße 60')&&str_contains($confirmed['text'],'keine Kaution'),'Confirmed service instructions missing');
$shipMail=mmb_booking_message($ship,'reminder3');assert_mail(str_contains($shipMail['text'],'Rücksendeetiketten')&&!str_contains($shipMail['text'],'Abhol- und Rückgabeadresse:'),'Shipping instructions missing');
$db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$db->exec('CREATE TABLE booking_mail_jobs (booking_id INTEGER,event_key TEXT,rental_start TEXT,recipient TEXT,status TEXT,created_at TEXT,sent_at TEXT, UNIQUE(booking_id,event_key,rental_start))');assert_mail(mmb_reminder_claim($db,$r,'reminder7'),'Initial claim');assert_mail(!mmb_reminder_claim($db,$r,'reminder7'),'Duplicate claim');assert_mail(mmb_reminder_claim($db,$r,'reminder3'),'Independent reminder');
echo "PASS: 9 complete responsive templates, XSS escaping, old bookings, addresses, custom text, reminder scheduling and duplicate suppression\n";

$legacyMail=mmb_booking_message(['id'=>900,'customer_name'=>'Test Altbuchung','box_id'=>3,'total_amount'=>124,'fulfillment_method'=>'shipping','fulfillment_price_delta'=>80],'confirmed');
assert_mail(str_contains($legacyMail['text'],'80,00 €')&&str_contains($legacyMail['text'],'124,00 €'),'Legacy mail freight/total missing');
assert_mail(str_contains($legacyMail['html'],'mietmichbox-logo.png')&&str_contains($legacyMail['html'],'white-space:nowrap'),'Brand logo and phone wrapping protection missing');
assert_mail(!str_contains($legacyMail['html'],'border-radius'),'Mail shell must stay square');

// Reproduce the saved 139 + 60 invoice with the old canonical snapshot still at 139.
$photo=mmb_order_quote(['photo'=>'digital'],'2030-01-11','2030-01-13','delivery');
$delivery=['id'=>900,'customer_name'=>'TEST Lieferung','order'=>$photo,'price_total'=>199,'fulfillment_method'=>'delivery','fulfillment_price_delta'=>0,'pricing_details'=>['shipping_delta'=>60]];
foreach(['updated','confirmed','reminder7','reminder3'] as $mode){
 $m=mmb_booking_message($delivery,$mode);
 foreach(['text','html'] as $format){
  assert_mail(str_contains($m[$format],'199,00 €')&&str_contains($m[$format],'Lieferkosten: 60,00 €'),'Saved delivery fee/total missing: '.$mode);
  assert_mail(!str_contains($m[$format],'Individuelle Preisanpassung')&&!str_contains($m[$format],'nach Angebot hinzu')&&!str_contains($m[$format],'nach Entfernung auf Angebot'),'Agreed delivery still treated as provisional: '.$mode);
 }
}
$delivery['total_amount']=189;
assert_mail(str_contains(mmb_booking_message($delivery)['text'],'Individuelle Preisanpassung: -10,00 €'),'Real discount must remain separate from delivery');
$delivery['pricing_details']=['shipping_delta'=>0];$delivery['total_amount']=139;
assert_mail(str_contains(mmb_booking_message($delivery)['text'],'nach Angebot hinzu'),'Unagreed delivery must remain provisional');
$delivery['pricing_details']['fulfillment_cost_confirmed']=true;
assert_mail(!str_contains(mmb_booking_message($delivery)['text'],'nach Angebot hinzu'),'Explicitly free delivery must not request another offer');

foreach(['delivery','delivery_setup'] as $method){
 $timed=$b;$timed['fulfillment_method']=$method;$timed['fulfillment_details']['preferred_time']='16:00';$timed['fulfillment_details']['preferred_time_end']='16:30';$timed['fulfillment_details']['preferred_time_confirmed']=true;
 foreach(['submission','internal','updated','confirmed','rejected','cancelled','alternative','reminder7','reminder3'] as $mode){
  $m=mmb_booking_message($timed,$mode);
  foreach(['text','html'] as $format){
   assert_mail(str_contains($m[$format],'16:00–16:30 Uhr (bestätigt)'),'Confirmed window missing: '.$mode);
   assert_mail(str_contains($m[$format],'Mietende:')&&str_contains($m[$format],booking_delivery_collection_note()),'Delivery collection instructions missing: '.$mode);
   assert_mail(!str_contains($m[$format],'Rückgabe')&&!str_contains($m[$format],'noch abzustimmen'),'Delivery still asks customer to return equipment: '.$mode);
  }
 }
 $timed['fulfillment_details']['preferred_time_confirmed']=false;
 assert_mail(str_contains(mmb_booking_message($timed)['text'],'16:00–16:30 Uhr (noch abzustimmen)'),'Unconfirmed window missing');
 unset($timed['fulfillment_details']['preferred_time_end']);$timed['fulfillment_details']['preferred_time_confirmed']=true;
 assert_mail(str_contains(mmb_booking_message($timed)['text'],'16:00 Uhr (bestätigt)'),'Confirmed single time missing');
}
assert_mail(str_contains(mmb_booking_message($pickup,'confirmed')['text'],'Rückgabe zur vereinbarten Uhrzeit'),'Pickup return instructions lost');

foreach(['shipping','delivery','delivery_setup'] as $method){
 $facts=mmb_reminder_service(['fulfillment_method'=>$method],mmb_communication_config());
 assert_mail(!str_contains(implode(' ',$facts),'Barzahlung bei Abholung')&&!str_contains(implode(' ',$facts),'Bei Abholung ist Barzahlung'),'Pickup cash in non-pickup reminder');
}
