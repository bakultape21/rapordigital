<?php
defined('BASEPATH') or exit('No direct script access allowed');

class Dashboard extends MX_Controller
{

	private $prefix         = 'dashboard';
	private $url            = 'dashboard';
	private $table_db       = '';
	private $table_prefix   = '';
	private $title 			= __CLASS__;

	public function index()
	{
		$data['title']		= ucwords(str_replace('_', ' ', $this->title));
		$data['breadcrumb'] = [$this->title => base_url() . $this->url];
		$data['url']		= base_url() . $this->url;
		$data['prefix']		= $this->prefix;

		$data['plugin'] 	= ['datatables'];

		$q_elemen_data = [
			'table'=> 't_sekolah_elemen s',
			'join'=> [['t_guru g', 'g.sekolah_id= s.sekolah_id'], 
					 ['t_sekolah_elemen_data td', 'td.sekolah_elemen_id= s.sekolah_elemen_id']],
			'where'=> ['guru_id'=> login_data('user_id'), 'sekolah_elemen_status'=> 1],
			'order'=> ['td.elemen_nomor', 'asc']
		];

		$q_notif=[
			'table'=> 't_notifikasi_update'];
		$data['notifikasi']= $this->m_global->get($q_notif);

		$data['elemen']= $this->m_global->get($q_elemen_data);
		$data['kelompok']= $this->m_global->get(['table'=> 't_master_elemen_kelompok']);
		$data['kelas']= $this->m_global->get(['table'=> 't_kelas_belajar', 'where'=> ['guru_id'=> login_data('user_id')]]);

		$data['kuota']= $this->m_global->get([
			'table'=> 't_guru g',
			'select'=> 'batas_semester, count(kelas_id) as kuota_saat_ini, guru_nama',
			'join'=> [['t_kelas_belajar k', 'k.guru_id= g.guru_id', 'left']],
			'where'=> ['g.guru_id'=> login_data('user_id')]

			])[0];

		$this->template->display('index', $data);

	}
	public function set_elemen(){
		if ($_POST) {
			$this->load->model('M_helpers');

			$cek_sekolah= $this->m_global->get(['table'=> 't_sekolah_elemen', 'where'=> ['sekolah_id'=> login_data('sekolah_id')]]);

			

			if ($cek_sekolah ==null) {
				
				$kelompok= $this->m_global->get(['table'=> 't_master_elemen_kelompok', 'where'=> ['kelompok_id'=> $_POST['kelompok_id']]])[0];
				$insert= [
					'table'=> 't_sekolah_elemen',
					'datas'=> [
						'sekolah_elemen_kelompok_id'=> $kelompok->kelompok_id,
						// 'elemen_nomor'=> $kelompok->elemen_nomor,
						'sekolah_elemen_status'=> 1,
						'sekolah_id'=> login_data('sekolah_id')]];

				$sekolah_elemen_id=$this->m_global->insert($insert)['id'];

				$this->M_helpers->set_elemen_data($sekolah_elemen_id);

				$result['status']     = 1;
				$result['message']    = 'Elemen Berhasil Ditambahkan';

				echo json_encode($result);	

			}else{

				$result['status']     = 2;
				$result['message']    = 'Elemen Sudah Ada';

				echo json_encode($result);	
			}
		}
	}
}

/* End of file Dashboard.php */
/* Location: ./application/modules/dashboard/controllers/Dashboard.php */
