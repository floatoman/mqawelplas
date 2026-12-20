<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use Illuminate\Http\Request;

class IndexController extends Controller
{
    public function index(){
        return view('frontend.index');
    }

    public function submitContact(Request $request){
        $Contact= new Contact();
        $Contact->ip_address= $request->ip();
        $Contact->name= $request->name;
        $Contact->email= $request->email;
        $Contact->phone= $request->phone;
        $Contact->company_name= $request->company_name;
        // Only the purposes the admin list understands; anything else is stored as empty.
        $Contact->purpose= in_array($request->purpose, ['registration', 'consultation', 'training', 'other'], true) ? $request->purpose : null;
        $Contact->title= $request->title;
        $Contact->description= $request->description;
        $Contact->is_open= 0;
        $Contact->save();

        //Redirect to success page.

        return view('frontend.form-submitted');
    }
}
